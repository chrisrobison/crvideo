<?php
declare(strict_types=1);

/** The only read path into tenant workspaces (served by view.php). */
final class Viewer
{
    /**
     * The channel $key grants access to, or null. A key is either the channel's
     * public id (approved public channels, members, invited viewers) or its
     * share token (only while the channel is unlisted).
     */
    public static function resolve(string $key, ?array $user): ?array
    {
        if (preg_match('/^[0-9a-f]{32}$/', $key) !== 1) {
            return null;
        }
        $channel = Db::one(
            'SELECT c.*, o.public_id AS org_public_id, o.plan FROM channels c JOIN organizations o ON o.id = c.org_id
             WHERE c.public_id = ? OR c.share_token = ?',
            [$key, $key],
        );
        if ($channel === null || $channel['review_state'] === 'suspended') {
            return null;
        }
        if (hash_equals($channel['share_token'], $key)) {
            return $channel['visibility'] === 'unlisted' ? $channel : null;
        }
        if ($channel['visibility'] === 'public' && $channel['review_state'] === 'approved' && Orgs::plan($channel['plan'])['public_eligible']) {
            return $channel;
        }
        if ($user === null) {
            return null;
        }
        $allowed = Db::one(
            'SELECT 1 FROM memberships WHERE org_id = ? AND user_id = ?
             UNION SELECT 1 FROM channel_viewers WHERE channel_id = ? AND email = ?',
            [$channel['org_id'], $user['id'], $channel['id'], $user['email']],
        );
        return $allowed === null ? null : $channel;
    }

    /**
     * A viewer-safe projection of one workspace file. $path is the part after
     * view.php/<key>/ and is matched against a fixed list, never joined as given.
     */
    public static function file(array $channel, string $path): ?array
    {
        $ws = Orgs::workspace($channel['org_public_id']);
        $dir = "$ws/channels/{$channel['slug']}";
        $read = static function (string $file): ?array {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            return is_array($data) ? $data : null;
        };

        if ($path === 'channels/c/schedule.json') {
            $schedule = $read("$dir/schedule.json");
            return $schedule === null ? null : array_diff_key($schedule, ['_publish' => 1, '_studio' => 1]);
        }
        if ($path === 'channels/c/theme.json' || $path === 'channels/c/bump-schedule.json') {
            return $read("$dir/" . basename($path));
        }
        if ($path === 'channels/c/meta.json') {
            $meta = $read("$dir/meta.json");
            return $meta === null ? null : ['name' => $channel['name']]
                + array_intersect_key($meta, array_flip(['description', 'anchor', 'theme', 'fixAllCapsTitles']));
        }
        $catalog = $read("$dir/catalog.json");
        if ($catalog === null) {
            return null;
        }
        if ($path === 'channels/c/catalog.json') {
            return array_intersect_key($catalog, array_flip(['schema_version', 'title', 'items', 'series']));
        }
        if (preg_match('#^series/([a-z0-9][a-z0-9-]{0,99})/series\.json$#', $path, $m) !== 1
            || !in_array("../../$path", array_column($catalog['series'] ?? [], 'ref'), true)) {
            return null;
        }
        $series = $read("$ws/$path");
        if ($series === null) {
            return null;
        }
        $episodes = [];
        foreach ($series['episodes'] ?? [] as $e) {
            if (($e['status'] ?? null) !== 'approved' || ($e['rights']['status'] ?? null) === 'restricted') {
                continue;
            }
            // Rights notes and provenance (which names a person) stay private.
            $episodes[] = array_diff_key($e, ['rights' => 1, 'provenance' => 1]);
        }
        return array_intersect_key($series, array_flip(['schema_version', 'id', 'title', 'description'])) + ['episodes' => $episodes];
    }
}
