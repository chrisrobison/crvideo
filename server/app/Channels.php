<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/AdminSupport.php';

/** Tenant channel records: ownership, visibility, sharing. */
final class Channels
{
    public static function authorize(array $user, mixed $publicId, string $permission): array
    {
        $channel = is_string($publicId) ? Db::one(
            'SELECT c.*, o.public_id AS org_public_id, o.plan, m.role FROM channels c
             JOIN organizations o ON o.id = c.org_id
             JOIN memberships m ON m.org_id = c.org_id AND m.user_id = ?
             WHERE c.public_id = ?',
            [$user['id'], $publicId],
        ) : null;
        if ($channel === null) {
            throw new ApiError('Not found.', 404);
        }
        Orgs::requirePermission($channel['role'], $permission);
        return $channel;
    }

    public static function create(array $user, array $body): array
    {
        $org = Orgs::authorize($user, $body['org_id'] ?? null, 'channel.create');
        $name = Input::string($body, 'name', 100);
        return Db::transaction(static function () use ($user, $org, $name) {
            // Row lock: concurrent requests cannot both pass the limit check.
            $locked = Db::one('SELECT plan FROM organizations WHERE id = ? FOR UPDATE', [$org['id']]);
            $count = (int) Db::one('SELECT COUNT(*) n FROM channels WHERE org_id = ? FOR UPDATE', [$org['id']])['n'];
            if ($count >= Orgs::plan($locked['plan'])['channels']) {
                throw new ApiError('Your plan\'s channel limit is reached.', 403);
            }
            $publicId = bin2hex(random_bytes(16));
            $slug = 'ch-' . substr($publicId, 0, 12);
            Db::run(
                'INSERT INTO channels (public_id, org_id, slug, name, share_token) VALUES (?, ?, ?, ?, ?)',
                [$publicId, $org['id'], $slug, $name, bin2hex(random_bytes(16))],
            );
            Orgs::withLock($org['public_id'], static function (string $ws) use ($slug, $name): void {
                admin_atomic_write_json("$ws/channels/$slug/meta.json", ['name' => $name, 'anchor' => gmdate('Y-m-d\TH:i:sP')]);
                admin_atomic_write_json("$ws/channels/$slug/catalog.json", ['schema_version' => 2, 'title' => $name, 'items' => [], 'series' => []]);
            });
            Audit::log('channel.create', (int) $user['id'], (int) $org['id'], $publicId);
            return ['id' => $publicId];
        });
    }

    /** Removes a channel. Its files are moved aside, not erased, so it can be recovered. */
    public static function delete(array $user, array $body): void
    {
        $channel = self::authorize($user, $body['channel_id'] ?? null, 'channel.create');
        if (($body['confirm_name'] ?? null) !== $channel['name']) {
            throw new ApiError('Type the channel name to confirm deletion.');
        }
        Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel): void {
            $trash = "$ws/trash/{$channel['slug']}-" . time();
            if (!is_dir($trash)) {
                mkdir($trash, 0770, true);
            }
            foreach (['channels', 'series'] as $kind) {
                if (is_dir("$ws/$kind/{$channel['slug']}")) {
                    rename("$ws/$kind/{$channel['slug']}", "$trash/$kind");
                }
            }
        });
        Db::run('DELETE FROM channels WHERE id = ?', [$channel['id']]);
        Audit::log('channel.delete', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
    }

    public static function listForUser(array $user): array
    {
        return array_map(static fn (array $c) => [
            'id' => $c['public_id'],
            'org_id' => $c['org_public_id'],
            'name' => $c['name'],
            'visibility' => $c['visibility'],
            'review_state' => $c['review_state'],
            'role' => $c['role'],
            // Only people who may change sharing see the secret link.
            'share_key' => in_array('channel.settings', Orgs::PERMISSIONS[$c['role']], true) ? 't-' . $c['share_token'] : null,
            'watch_key' => 't-' . $c['public_id'],
        ], Db::all(
            'SELECT c.*, o.public_id AS org_public_id, m.role FROM channels c
             JOIN organizations o ON o.id = c.org_id
             JOIN memberships m ON m.org_id = c.org_id AND m.user_id = ?
             ORDER BY c.name, c.id',
            [$user['id']],
        ));
    }

    public static function setVisibility(array $user, array $body): void
    {
        $channel = self::authorize($user, $body['channel_id'] ?? null, 'channel.settings');
        $visibility = $body['visibility'] ?? '';
        if (!in_array($visibility, ['private', 'unlisted', 'public'], true)) {
            throw new ApiError('Visibility must be private, unlisted or public.');
        }
        if ($visibility === 'public' && !Orgs::plan($channel['plan'])['public_eligible']) {
            throw new ApiError('Your plan does not include the public catalog.', 403);
        }
        // Choosing "public" only queues a human review; it never lists the channel.
        Db::run(
            "UPDATE channels SET visibility = ?, review_state = IF(? = 'public' AND review_state IN ('draft','changes_requested'), 'submitted', review_state) WHERE id = ?",
            [$visibility, $visibility, $channel['id']],
        );
        Audit::log('channel.visibility', (int) $user['id'], (int) $channel['org_id'], "{$channel['public_id']}:$visibility");
    }

    public static function rotateShareLink(array $user, array $body): void
    {
        $channel = self::authorize($user, $body['channel_id'] ?? null, 'channel.settings');
        Db::run('UPDATE channels SET share_token = ? WHERE id = ?', [bin2hex(random_bytes(16)), $channel['id']]);
        Audit::log('channel.share_rotate', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
    }

    public static function setViewer(array $user, array $body, bool $allow): void
    {
        $channel = self::authorize($user, $body['channel_id'] ?? null, 'channel.settings');
        $email = Input::email($body);
        if ($allow) {
            if ((int) Db::one('SELECT COUNT(*) n FROM channel_viewers WHERE channel_id = ?', [$channel['id']])['n'] >= 500) {
                throw new ApiError('Invitation limit reached.', 403);
            }
            Db::run('INSERT IGNORE INTO channel_viewers (channel_id, email) VALUES (?, ?)', [$channel['id'], $email]);
        } else {
            Db::run('DELETE FROM channel_viewers WHERE channel_id = ? AND email = ?', [$channel['id'], $email]);
        }
        Audit::log($allow ? 'channel.viewer_add' : 'channel.viewer_remove', (int) $user['id'], (int) $channel['org_id'], "{$channel['public_id']}:$email");
    }

    /** Approved, public and currently entitled: the only rows the catalog may show. */
    public static function catalog(): array
    {
        $rows = Db::all(
            "SELECT c.public_id, c.name, o.name AS programmer, o.plan FROM channels c JOIN organizations o ON o.id = c.org_id
             WHERE c.visibility = 'public' AND c.review_state = 'approved' ORDER BY c.name, c.id",
        );
        return array_values(array_map(
            static fn (array $c) => ['watch_key' => 't-' . $c['public_id'], 'name' => $c['name'], 'programmer' => $c['programmer']],
            array_filter($rows, static fn (array $c) => Orgs::plan($c['plan'])['public_eligible']),
        ));
    }
}
