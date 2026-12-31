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
        if ($channel === null) {
            return null;
        }
        $isStaff = $user !== null && in_array($user['platform_role'] ?? '', ['admin', 'reviewer'], true);
        if ($isStaff && hash_equals($channel['public_id'], $key)) {
            return $channel;
        }
        if ($channel['review_state'] === 'suspended') {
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

    /** The whole workspace, unfiltered, for the organization's own members
     *  (view.php/o-<org id>/...). Paths are matched, never joined as given. */
    public static function studioFile(string $orgPublicId, string $path): ?array
    {
        $ws = Orgs::workspace($orgPublicId);
        $read = static function (string $file): ?array {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            return is_array($data) ? $data : null;
        };
        $id = '[a-z0-9][a-z0-9-]{0,99}';
        if ($path === 'channels/channels.php') {
            $channels = [];
            foreach (glob("$ws/channels/*/meta.json") ?: [] as $file) {
                $meta = $read($file);
                if ($meta !== null && empty($meta['hidden'])) {
                    $channels[] = ['id' => basename(dirname($file))] + $meta;
                }
            }
            return ['channels' => $channels];
        }
        if ($path === 'bumps/list.php') {
            return ['bumps' => array_values(array_filter(array_map(
                static fn (string $f): ?array => ($d = $read($f)) === null ? null : ['id' => basename($f, '.json')] + $d,
                glob("$ws/bumps/*.json") ?: [],
            )))];
        }
        $files = 'meta|schedule|guide|catalog|programming|continuity|announcer|announcements|bump-schedule|theme';
        if (preg_match("#^channels/$id/(?:$files)\\.json$#", $path) === 1
            || preg_match("#^channels/$id/schedule\\.json\\.bak$#", $path) === 1
            || preg_match("#^series/$id/series\\.json$#", $path) === 1
            || preg_match("#^bumps/$id\\.json$#", $path) === 1) {
            return $read("$ws/$path");
        }
        return null;
    }

    /** Public channels show reviewed media only, to everyone who watches them. */
    private static function publicAudience(array $channel): bool
    {
        return $channel['visibility'] === 'public';
    }

    /** The channel's uploaded logo, the only binary served. */
    public static function logo(string $orgPublicId, string $slug, string $file): ?string
    {
        if (preg_match('/^logo-[0-9a-f]{12}\.(png|jpg|webp)$/', $file) !== 1 || preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/', $slug) !== 1) {
            return null;
        }
        $path = Orgs::workspace($orgPublicId) . "/channels/$slug/$file";
        return is_file($path) ? $path : null;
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
            if ($schedule === null) {
                return null;
            }
            $fillers = [];
            foreach (glob("$ws/series/{$channel['slug']}/series.json") ?: [] as $file) {
                foreach ($read($file)['episodes'] ?? [] as $e) {
                    if (($e['kind'] ?? null) === 'filler' && ($e['status'] ?? null) === 'approved') {
                        $fillers[] = $e;
                    }
                }
            }
            return Moderation::filterSchedule(array_diff_key($schedule, ['_publish' => 1, '_studio' => 1]), $channel, self::publicAudience($channel), $fillers);
        }
        if (in_array($path, ['channels/c/guide.json', 'channels/c/theme.json', 'channels/c/bump-schedule.json', 'channels/c/announcements.json'], true)) {
            return $read("$dir/" . basename($path));
        }
        if (preg_match('#^bumps/([a-z0-9][a-z0-9-]{0,59})\.json$#', $path, $m) === 1) {
            // Only bumps this channel actually schedules.
            $schedule = $read("$dir/bump-schedule.json");
            return in_array($m[1], array_column($schedule['rules'] ?? [], 'bumpId'), true) ? $read("$ws/bumps/{$m[1]}.json") : null;
        }
        if ($path === 'channels/c/meta.json') {
            $meta = $read("$dir/meta.json");
            return $meta === null ? null : ['name' => $channel['name']]
                + array_intersect_key($meta, array_flip(['description', 'anchor', 'theme', 'fixAllCapsTitles', 'logo', 'category', 'tags', 'editorial_statement', 'programmer', 'guide', 'regions', 'technical_requirements']));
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
        $episodes = Moderation::filterEpisodes($episodes, $channel, self::publicAudience($channel));
        return array_intersect_key($series, array_flip(['schema_version', 'id', 'title', 'description'])) + ['episodes' => $episodes];
    }
}
