<?php
declare(strict_types=1);

/**
 * Review of broadcaster media and global blocking.
 *
 * Each organization's use of a media item is reviewed once, then may be
 * scheduled freely. Public viewers only ever receive approved items. A blocked
 * key (takedown or quarantine) plays nowhere, for anyone.
 */
final class Moderation
{
    public const ITEM_STATES = ['unreviewed', 'pending', 'approved', 'rejected', 'restricted'];
    public const CHANNEL_STATES = ['submitted', 'under_review', 'changes_requested', 'approved', 'suspended', 'rejected'];

    /** The identity of a piece of media, however it was added. */
    public static function key(array $source): ?string
    {
        if (($source['provider'] ?? null) === 'youtube' && is_string($source['video_id'] ?? null)) {
            return "youtube:{$source['video_id']}";
        }
        $url = $source['url'] ?? $source['media_url'] ?? null;
        if (!is_string($url) || $url === '') {
            return null;
        }
        if (str_starts_with($url, 'cloud://')) {
            return 'asset:' . strtok(substr($url, 8), '.');
        }
        $p = parse_url($url);
        if (!isset($p['host'])) {
            return "url:$url";
        }
        return 'url:' . strtolower($p['scheme'] ?? 'https') . '://' . strtolower($p['host']) . (isset($p['port']) ? ":{$p['port']}" : '')
            . ($p['path'] ?? '/') . (isset($p['query']) ? "?{$p['query']}" : '');
    }

    private static function itemKey(array $item): ?string
    {
        $source = is_array($item['source'] ?? null) ? $item['source'] : [];
        return self::key($source + ['media_url' => $item['media_url'] ?? $item['source_url'] ?? null]);
    }

    /** Registers every video of a channel so it can be reviewed. */
    public static function register(array $channel): void
    {
        $ws = Orgs::workspace($channel['org_public_id']);
        $catalog = json_decode((string) @file_get_contents("$ws/channels/{$channel['slug']}/catalog.json"), true) ?: [];
        foreach ($catalog['series'] ?? [] as $ref) {
            if (preg_match('#^\.\./\.\./series/([a-z0-9][a-z0-9-]{0,99})/series\.json$#', (string) ($ref['ref'] ?? ''), $m) !== 1) {
                continue;
            }
            $series = json_decode((string) @file_get_contents("$ws/series/{$m[1]}/series.json"), true) ?: [];
            foreach ($series['episodes'] ?? [] as $e) {
                self::registerOne((int) $channel['org_id'], $e);
            }
        }
    }

    public static function registerOne(int $orgId, array $episode): void
    {
        $key = self::itemKey($episode);
        if ($key === null) {
            return;
        }
        Db::run(
            'INSERT IGNORE INTO content_items (org_id, key_hash, canonical_key, title, description, provenance, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$orgId, hash('sha256', $key), mb_substr($key, 0, 1100), mb_substr((string) ($episode['title'] ?? $key), 0, 300),
                mb_substr((string) ($episode['description'] ?? ''), 0, 2000),
                json_encode(($episode['provenance'] ?? []) + ['rights' => $episode['rights'] ?? null]), time()],
        );
    }

    /** @return array<string,true> hashes of blocked keys */
    private static function blocked(): array
    {
        return array_fill_keys(array_column(Db::all('SELECT key_hash FROM blocked_keys'), 'key_hash'), true);
    }

    /**
     * Applies blocks (always) and approval (public audiences) to a schedule.
     * A removed program keeps its slot: an approved filler plays there if the
     * channel has one, otherwise the slot shows the channel's slate.
     */
    public static function filterSchedule(array $schedule, array $channel, bool $publicAudience, array $fillers = []): array
    {
        $blocked = self::blocked();
        $approved = $publicAudience ? self::approved((int) $channel['org_id']) : [];
        $allowed = static function (?string $key) use ($blocked, $approved, $publicAudience): bool {
            if ($key === null) {
                return false;
            }
            $hash = hash('sha256', $key);
            return !isset($blocked[$hash]) && (!$publicAudience || isset($approved[$hash]));
        };
        $fillers = array_values(array_filter($fillers, static fn (array $f) => $allowed(self::itemKey($f))));

        foreach ($schedule['blocks'] ?? [] as $b => $block) {
            foreach ($block['items'] ?? [] as $i => $item) {
                if (($item['type'] ?? 'video') !== 'video') {
                    continue;
                }
                $key = self::itemKey($item);
                if ($allowed($key)) {
                    if ($publicAudience) { // show the title that was reviewed
                        $item['title'] = $approved[hash('sha256', $key)]['title'];
                        $item['description'] = $approved[hash('sha256', $key)]['description'];
                    }
                } else {
                    $filler = null;
                    foreach ($fillers as $f) {
                        if ($f['duration'] <= $item['duration']) {
                            $filler = $f;
                            break;
                        }
                    }
                    // A shorter filler plays, and the player shows the slate for the rest of the slot.
                    $item = $filler === null
                        ? ['type' => 'gap', 'start' => $item['start'], 'duration' => $item['duration']]
                        : ['type' => 'video', 'id' => $filler['id'], 'start' => $item['start'], 'duration' => $item['duration'], 'title' => $filler['title'],
                            'media_url' => Providers::mediaUrl($filler['source']), 'source_url' => $filler['source']['url'], 'source' => $filler['source']];
                }
                $schedule['blocks'][$b]['items'][$i] = $item;
            }
        }
        return $schedule;
    }

    /** @return array<string,array{title:string,description:string}> */
    private static function approved(int $orgId): array
    {
        $out = [];
        foreach (Db::all("SELECT key_hash, title, description FROM content_items WHERE org_id = ? AND state = 'approved'", [$orgId]) as $row) {
            $out[$row['key_hash']] = $row;
        }
        return $out;
    }

    public static function filterEpisodes(array $episodes, array $channel, bool $publicAudience): array
    {
        $blocked = self::blocked();
        $approved = $publicAudience ? self::approved((int) $channel['org_id']) : [];
        $out = [];
        foreach ($episodes as $e) {
            $key = self::itemKey($e);
            $hash = $key === null ? '' : hash('sha256', $key);
            if (!isset($blocked[$hash]) && (!$publicAudience || isset($approved[$hash]))) {
                $out[] = $publicAudience ? ['title' => $approved[$hash]['title'], 'description' => $approved[$hash]['description']] + $e : $e;
            }
        }
        return $out;
    }

    public static function block(string $key, string $state, string $reason, ?int $actorId, ?int $complaintId = null): void
    {
        if (!in_array($state, ['takedown', 'quarantined'], true)) {
            throw new ApiError('state must be takedown or quarantined.');
        }
        Db::run(
            'INSERT INTO blocked_keys (key_hash, canonical_key, state, reason, complaint_id, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE state = VALUES(state), reason = VALUES(reason)',
            [hash('sha256', $key), $key, $state, mb_substr($reason, 0, 500), $complaintId, $actorId, time()],
        );
        // An uploaded file is also blocked by its content, so re-uploading it does not evade the block.
        if (str_starts_with($key, 'asset:')) {
            $asset = Db::one('SELECT etag, bytes FROM media_assets WHERE public_id = ?', [substr($key, 6)]);
            if (($asset['etag'] ?? null) !== null) {
                $contentKey = "file:{$asset['etag']}:{$asset['bytes']}";
                Db::run('INSERT IGNORE INTO blocked_keys (key_hash, canonical_key, state, reason, complaint_id, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [hash('sha256', $contentKey), $contentKey, $state, mb_substr($reason, 0, 500), $complaintId, $actorId, time()]);
            }
        }
        Audit::log('content.block', $actorId, null, mb_substr("$state $key", 0, 190));
    }

    public static function unblock(string $key, ?int $actorId): void
    {
        Db::run('DELETE FROM blocked_keys WHERE key_hash = ?', [hash('sha256', $key)]);
        if (str_starts_with($key, 'asset:')) {
            $asset = Db::one('SELECT etag, bytes FROM media_assets WHERE public_id = ?', [substr($key, 6)]);
            if (($asset['etag'] ?? null) !== null) {
                $contentKey = "file:{$asset['etag']}:{$asset['bytes']}";
                Db::run('DELETE FROM blocked_keys WHERE key_hash = ?', [hash('sha256', $contentKey)]);
            }
        }
        Audit::log('content.unblock', $actorId, null, mb_substr($key, 0, 190));
    }

    public static function isBlocked(string $key): bool
    {
        return Db::one('SELECT 1 AS x FROM blocked_keys WHERE key_hash = ?', [hash('sha256', $key)]) !== null;
    }

    public static function reviewItem(array $reviewer, int $itemId, string $state, string $note = ''): void
    {
        if (!in_array($state, self::ITEM_STATES, true)) {
            throw new ApiError('Unknown state.');
        }
        Db::one('SELECT id FROM content_items WHERE id = ?', [$itemId]) ?? throw new ApiError('No such item.', 404);
        Db::run('UPDATE content_items SET state = ?, note = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?', [$state, mb_substr($note, 0, 500), $reviewer['id'], time(), $itemId]);
        Db::run('INSERT INTO content_reviews (item_id, actor_user_id, state, note, created_at) VALUES (?, ?, ?, ?, ?)', [$itemId, $reviewer['id'], $state, mb_substr($note, 0, 500), time()]);
        Audit::log('content.review', (int) $reviewer['id'], null, "item:$itemId $state");
    }

    public static function reviewChannel(?array $reviewer, string $channelId, string $state, string $note = ''): void
    {
        if (!in_array($state, self::CHANNEL_STATES, true)) {
            throw new ApiError('Unknown state.');
        }
        $channel = Db::one('SELECT id, org_id FROM channels WHERE public_id = ?', [$channelId]) ?? throw new ApiError('No such channel.', 404);
        Db::run('UPDATE channels SET review_state = ?, review_note = ?, listed_at = IF(? = \'approved\', COALESCE(listed_at, ?), listed_at) WHERE id = ?',
            [$state, mb_substr($note, 0, 500), $state, time(), $channel['id']]);
        Audit::log('channel.review', $reviewer === null ? null : (int) $reviewer['id'], (int) $channel['org_id'], "$channelId $state");
        Complaints::notify((int) $channel['org_id'], 'CURTV channel review', "Your channel's review status is now: $state.\n\n$note");
    }

    /**
     * Cron: notice when an approved remote source has been replaced, and send it
     * back to review. Detects changed size, ETag or date (files) and changed
     * title or author (YouTube). It cannot detect every change.
     */
    public static function revalidate(int $limit = 20, ?callable $signature = null): int
    {
        $signature ??= self::sourceSignature(...);
        $changed = 0;
        $rows = Db::all("SELECT id, org_id, canonical_key, source_signature FROM content_items WHERE state = 'approved' AND checked_at < ? ORDER BY checked_at LIMIT " . max(1, $limit), [time() - 86400]);
        foreach ($rows as $row) {
            $now = $signature($row['canonical_key']);
            Db::run('UPDATE content_items SET checked_at = ?, source_signature = COALESCE(?, source_signature) WHERE id = ?', [time(), $now, $row['id']]);
            if ($now !== null && $row['source_signature'] !== null && $now !== $row['source_signature']) {
                Db::run("UPDATE content_items SET state = 'pending', note = 'The source changed since it was approved.' WHERE id = ?", [$row['id']]);
                Audit::log('content.source_changed', null, (int) $row['org_id'], "item:{$row['id']}");
                $changed++;
            }
        }
        return $changed;
    }

    private static function sourceSignature(string $key): ?string
    {
        try {
            if (str_starts_with($key, 'youtube:')) {
                $r = SafeFetch::request('https://www.youtube.com/oembed?format=json&url=' . rawurlencode('https://www.youtube.com/watch?v=' . substr($key, 8)), 'GET', 100000);
                $d = json_decode($r['body'], true);
                return isset($d['title']) ? hash('sha256', $d['title'] . "\n" . ($d['author_name'] ?? '')) : null;
            }
            if (str_starts_with($key, 'url:')) {
                $r = SafeFetch::request(substr($key, 4), 'HEAD');
                $parts = [$r['headers']['etag'] ?? '', $r['headers']['content-length'] ?? '', $r['headers']['last-modified'] ?? ''];
                return $r['status'] === 200 && implode('', $parts) !== '' ? hash('sha256', implode("\n", $parts)) : null;
            }
        } catch (ApiError) {
            return null; // unreachable now; try again another day
        }
        return null;
    }
}
