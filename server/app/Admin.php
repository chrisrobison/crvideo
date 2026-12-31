<?php
declare(strict_types=1);

/** Platform operations. Reviewers handle review and reports; only platform
 *  administrators change entitlements, lineups, announcements or accounts. */
final class Admin
{
    public static function requireRole(array $user, bool $adminOnly = false): void
    {
        if (!in_array($user['platform_role'], $adminOnly ? ['admin'] : ['admin', 'reviewer'], true)) {
            throw new ApiError($adminOnly ? 'Platform administrators only.' : 'Reviewers only.', 403);
        }
    }

    public static function get(array $user, string $action, array $query): array
    {
        self::requireRole($user, in_array($action, ['organizations', 'audit', 'health'], true));
        $limit = 200;
        return match ($action) {
            'queue' => [
                'channels' => Db::all(
                    "SELECT c.public_id AS id, c.name, c.review_state, c.review_note, c.featured, o.name AS organization, o.plan
                     FROM channels c JOIN organizations o ON o.id = c.org_id
                     WHERE c.visibility = 'public' OR c.review_state = 'suspended' ORDER BY FIELD(c.review_state, 'submitted', 'under_review') DESC, c.id LIMIT $limit",
                ),
                'items' => array_map(static fn (array $i) => ['provenance' => json_decode((string) $i['provenance'], true)] + $i, Db::all(
                    "SELECT i.id, i.title, i.canonical_key, i.state, i.note, i.provenance, o.name AS organization
                     FROM content_items i JOIN organizations o ON o.id = i.org_id
                     WHERE i.state = 'pending' AND EXISTS (SELECT 1 FROM channels c WHERE c.org_id = i.org_id AND c.visibility = 'public')
                     ORDER BY i.created_at LIMIT $limit",
                )),
                'complaints' => Db::all("SELECT id, public_id, type, status, channel_name, canonical_key, claimant_name, claimant_email, description, counter_notice, created_at FROM complaints WHERE status IN ('received','reviewing','counter_notice') ORDER BY created_at LIMIT $limit"),
                'blocked' => Db::all("SELECT canonical_key, state, reason, created_at FROM blocked_keys ORDER BY created_at DESC LIMIT $limit"),
            ],
            'organizations' => ['organizations' => Db::all(
                "SELECT o.public_id AS id, o.name, o.plan, o.storage_plan, (SELECT COUNT(*) FROM channels c WHERE c.org_id = o.id) AS channels,
                        (SELECT COALESCE(SUM(bytes), 0) FROM media_assets a WHERE a.org_id = o.id) AS storage_bytes
                 FROM organizations o ORDER BY o.id DESC LIMIT $limit",
            )],
            'audit' => ['entries' => Db::all("SELECT a.action, a.target, a.created_at, u.email AS actor FROM audit_log a LEFT JOIN users u ON u.id = a.actor_user_id ORDER BY a.id DESC LIMIT $limit")],
            'health' => Health::check(),
            default => throw new ApiError('Unknown action.', 404),
        };
    }

    public static function post(array $user, string $action, array $body): array
    {
        self::requireRole($user, in_array($action, ['set_plan', 'lineup', 'announce', 'feature', 'reconcile_storage', 'disable_user'], true));
        $note = is_string($body['note'] ?? null) ? mb_substr($body['note'], 0, 500) : '';
        switch ($action) {
            case 'review_item':
                Moderation::reviewItem($user, (int) ($body['id'] ?? 0), (string) ($body['state'] ?? ''), $note);
                return [];
            case 'review_channel':
                Moderation::reviewChannel($user, (string) ($body['id'] ?? ''), (string) ($body['state'] ?? ''), $note);
                return [];
            case 'complaint':
                Complaints::decide($user, (int) ($body['id'] ?? 0), (string) ($body['status'] ?? ''), $note, is_string($body['media'] ?? null) ? $body['media'] : null);
                return [];
            case 'block':
                Moderation::block(Input::string($body, 'media', 1100), (string) ($body['state'] ?? 'takedown'), Input::string($body, 'note', 500), (int) $user['id']);
                return [];
            case 'unblock':
                Moderation::unblock(Input::string($body, 'media', 1100), (int) $user['id']);
                return [];
            case 'set_plan':
                $org = Db::one('SELECT id FROM organizations WHERE public_id = ?', [(string) ($body['org_id'] ?? '')]) ?? throw new ApiError('No such organization.', 404);
                $plan = ($body['plan'] ?? '') === '' ? null : (string) $body['plan'];
                $kind = ($body['kind'] ?? null) === 'storage' || ($plan !== null && str_starts_with($plan, 'storage_')) ? 'storage' : 'plan';
                $days = (int) ($body['days'] ?? 0);
                Billing::override((int) $org['id'], $plan, $days > 0 ? time() + $days * 86400 : null, Input::string($body, 'note', 250), (int) $user['id'], $kind);
                return [];
            case 'lineup':
                Lineups::save($user, $body);
                return [];
            case 'feature':
                Db::run('UPDATE channels SET featured = ? WHERE public_id = ?', [($body['featured'] ?? false) === true ? 1 : 0, (string) ($body['id'] ?? '')]);
                Audit::log('channel.feature', (int) $user['id'], null, (string) ($body['id'] ?? ''));
                return [];
            case 'announce':
                Db::run('INSERT INTO announcements (message, audience, ends_at, created_at) VALUES (?, ?, ?, ?)', [
                    Input::string($body, 'message', 500), ($body['audience'] ?? '') === 'everyone' ? 'everyone' : 'broadcasters',
                    (int) ($body['days'] ?? 0) > 0 ? time() + (int) $body['days'] * 86400 : null, time(),
                ]);
                return [];
            case 'disable_user':
                $target = Db::one('SELECT id FROM users WHERE email = ?', [strtolower(Input::string($body, 'email', 255))]) ?? throw new ApiError('No such account.', 404);
                if ((int) $target['id'] === (int) $user['id']) {
                    throw new ApiError('You cannot disable your own account.');
                }
                Db::run('UPDATE users SET disabled_at = NOW(), session_version = session_version + 1 WHERE id = ?', [$target['id']]);
                Audit::log('user.disable', (int) $user['id'], null, "user:{$target['id']}");
                return [];
            case 'reconcile_storage':
                return Storage::reconcile();
            default:
                throw new ApiError('Unknown action.', 404);
        }
    }

    public static function announcements(string $audience): array
    {
        return Db::all(
            "SELECT message FROM announcements WHERE (ends_at IS NULL OR ends_at > ?) AND audience IN ('everyone', ?) ORDER BY id DESC LIMIT 3",
            [time(), $audience],
        );
    }
}
