<?php
declare(strict_types=1);

/** Copyright and abuse reports, takedown, counter-notices and repeat infringers.
 *  The process is configurable and audited; it is not legal advice and does not
 *  by itself establish any legal protection. */
final class Complaints
{
    public const STATUSES = ['received', 'reviewing', 'actioned', 'rejected', 'counter_notice', 'restored', 'withdrawn'];

    public static function notify(int $orgId, string $subject, string $text): void
    {
        foreach (Db::all("SELECT u.email FROM memberships m JOIN users u ON u.id = m.user_id WHERE m.org_id = ? AND m.role = 'owner'", [$orgId]) as $owner) {
            try {
                Mailer::send($owner['email'], $subject, $text);
            } catch (Throwable $e) {
                error_log('curtv notify: ' . $e->getMessage());
            }
        }
    }

    /** Anonymous submission from the public report form. */
    public static function submit(array $body): array
    {
        RateLimit::hit('report:' . Http::ip(), 5, 3600);
        $type = ($body['type'] ?? null) === 'copyright' ? 'copyright' : 'abuse';
        $description = Input::string($body, 'description', 4000);
        $name = Input::string($body, 'name', 200, $type === 'copyright');
        $email = ($body['email'] ?? '') === '' && $type === 'abuse' ? null : Input::email($body);
        if ($type === 'copyright' && ($body['good_faith'] ?? null) !== true) {
            throw new ApiError('Confirm the statement of good faith and accuracy.');
        }
        $link = Input::string($body, 'link', 1000);
        $media = Input::string($body, 'media', 1100, false);
        // Find the channel behind a watch link without revealing anything to the reporter.
        $channel = preg_match('/(?:ch=t-|view\.php\/)?([0-9a-f]{32})/', $link, $m) === 1
            ? Db::one('SELECT org_id, name FROM channels WHERE public_id = ? OR share_token = ?', [$m[1], $m[1]]) : null;
        $id = bin2hex(random_bytes(16));
        Db::run(
            'INSERT INTO complaints (public_id, type, org_id, channel_name, canonical_key, claimant_name, claimant_email, description, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $type, $channel['org_id'] ?? null, $channel['name'] ?? null, $media === '' ? null : Moderation::key(['url' => $media]) ?? $media,
                $name, $email, "Link: $link\n\n$description", time(), time()],
        );
        return ['reference' => $id];
    }

    private static function record(int $complaintId, ?int $actorId, string $status, string $note): void
    {
        Db::run('UPDATE complaints SET status = ?, updated_at = ? WHERE id = ?', [$status, time(), $complaintId]);
        Db::run('INSERT INTO complaint_events (complaint_id, actor_user_id, status, note, created_at) VALUES (?, ?, ?, ?, ?)',
            [$complaintId, $actorId, $status, mb_substr($note, 0, 500), time()]);
        Audit::log('complaint.' . $status, $actorId, null, "complaint:$complaintId");
    }

    /** Reviewer decision. "actioned" with a media key blocks it everywhere. */
    public static function decide(array $reviewer, int $id, string $status, string $note, ?string $mediaKey = null): void
    {
        $c = Db::one('SELECT * FROM complaints WHERE id = ?', [$id]) ?? throw new ApiError('No such report.', 404);
        if (!in_array($status, self::STATUSES, true)) {
            throw new ApiError('Unknown status.');
        }
        $key = $mediaKey !== null && $mediaKey !== '' ? (Moderation::key(['url' => $mediaKey]) ?? $mediaKey) : $c['canonical_key'];
        if ($mediaKey !== null && preg_match('/^(youtube|asset|url):/', $mediaKey) === 1) {
            $key = $mediaKey;
        }
        if ($status === 'actioned') {
            if ($key === null) {
                throw new ApiError('Choose the media to block.');
            }
            Moderation::block($key, 'takedown', "Report {$c['public_id']}: $note", (int) $reviewer['id'], $id);
            Db::run('UPDATE complaints SET canonical_key = ? WHERE id = ?', [$key, $id]);
        }
        if ($status === 'restored' && $key !== null) {
            Moderation::unblock($key, (int) $reviewer['id']);
        }
        if ($status === 'restored') {
            Db::run('DELETE FROM complaint_strikes WHERE complaint_id = ?', [$id]);
        }
        self::record($id, (int) $reviewer['id'], $status, $note);

        // Tell every broadcaster using the media, and apply the repeat-infringer rule.
        $orgs = array_column(Db::all('SELECT DISTINCT org_id FROM content_items WHERE key_hash = ?', [hash('sha256', (string) $key)]), 'org_id');
        if ($c['org_id'] !== null) {
            $orgs[] = $c['org_id'];
        }
        foreach (array_unique($orgs) as $orgId) {
            if ($status === 'actioned' || $status === 'restored') {
                self::notify((int) $orgId, "CURTV: media " . ($status === 'actioned' ? 'removed' : 'restored'),
                    "Report reference {$c['public_id']}.\n\n$note\n\nYou can respond from your account page.");
            }
            if ($status === 'actioned' && $c['type'] === 'copyright') {
                Db::run('INSERT IGNORE INTO complaint_strikes (complaint_id, org_id) VALUES (?, ?)', [$id, (int) $orgId]);
                if ($c['org_id'] === null) {
                    Db::run('UPDATE complaints SET org_id = ? WHERE id = ? AND org_id IS NULL', [$orgId, $id]);
                }
                self::enforceRepeatLimit((int) $orgId, (int) $reviewer['id']);
            }
        }
    }

    private static function enforceRepeatLimit(int $orgId, int $actorId): void
    {
        $limit = max(1, (int) (Config::get('CRVIDEO_REPEAT_INFRINGER_LIMIT') ?? 3));
        $strikes = (int) Db::one('SELECT COUNT(DISTINCT complaint_id) AS n FROM complaint_strikes WHERE org_id = ?', [$orgId])['n'];
        if ($strikes >= $limit && Db::run("UPDATE channels SET review_state = 'suspended' WHERE org_id = ? AND review_state <> 'suspended'", [$orgId])->rowCount() > 0) {
            Audit::log('org.repeat_infringer', $actorId, $orgId, "strikes:$strikes");
            self::notify($orgId, 'CURTV: channels suspended', 'Your channels are suspended because of repeated copyright removals.');
        }
    }

    /** For the broadcaster: reports about their media (never the reporter's contact details). */
    public static function forOrg(array $user, mixed $orgId): array
    {
        $org = Orgs::authorize($user, $orgId, 'channel.settings');
        return Db::all("SELECT public_id AS reference, type, status, channel_name, canonical_key, created_at FROM complaints WHERE org_id = ? AND status <> 'received' ORDER BY id DESC LIMIT 100", [$org['id']]);
    }

    public static function counterNotice(array $user, array $body): void
    {
        $org = Orgs::authorize($user, $body['org_id'] ?? null, 'channel.settings');
        $c = Db::one("SELECT id FROM complaints WHERE public_id = ? AND org_id = ? AND status = 'actioned'", [Input::string($body, 'reference', 32), $org['id']])
            ?? throw new ApiError('No removal with that reference.', 404);
        $text = Input::string($body, 'statement', 4000);
        if (($body['good_faith'] ?? null) !== true) {
            throw new ApiError('Confirm the statement of good faith and accuracy.');
        }
        Db::run('UPDATE complaints SET counter_notice = ? WHERE id = ?', [$text, $c['id']]);
        self::record((int) $c['id'], (int) $user['id'], 'counter_notice', 'Counter-notice submitted.');
    }

    /** Cron: drop reporters' personal data from closed reports after the retention period. */
    public static function purge(): int
    {
        $days = max(30, (int) (Config::get('CRVIDEO_COMPLAINT_RETENTION_DAYS') ?? 1095));
        return Db::run(
            "UPDATE complaints SET claimant_name = NULL, claimant_email = NULL, description = '[removed after retention period]', counter_notice = NULL
             WHERE status IN ('rejected','restored','withdrawn','actioned') AND updated_at < ? AND claimant_name IS NOT NULL",
            [time() - $days * 86400],
        )->rowCount();
    }
}
