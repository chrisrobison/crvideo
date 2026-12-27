<?php
declare(strict_types=1);

require_once __DIR__ . '/../channel-admin.php';

/** Broadcaster content operations, always inside the channel owner's workspace.
 *  Deliberately narrow: no outbound fetches, and the only subprocess is the
 *  existing publisher with server-chosen arguments. */
final class Studio
{
    private const MAX_EPISODES = 500;
    private const MAX_BLOCKS = 24;
    private const RIGHTS = ['creator_permission', 'licensed', 'public_domain', 'own_work'];

    /** Each channel has one broadcaster-managed series, named after the channel. */
    private static function seriesPath(string $workspace, array $channel): string
    {
        return "$workspace/series/{$channel['slug']}/series.json";
    }

    private static function readJson(string $path): ?array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        return is_array($data) ? $data : null;
    }

    public static function details(array $user, mixed $channelId): array
    {
        $channel = Channels::authorize($user, $channelId, 'channel.view');
        $ws = Orgs::workspace($channel['org_public_id']);
        $series = self::readJson(self::seriesPath($ws, $channel));
        $programming = self::readJson("$ws/channels/{$channel['slug']}/programming.json");
        $viewers = in_array('channel.settings', Orgs::PERMISSIONS[$channel['role']], true)
            ? array_column(Db::all('SELECT email FROM channel_viewers WHERE channel_id = ? ORDER BY email', [$channel['id']]), 'email')
            : [];
        return [
            'videos' => array_map(static fn (array $e) => [
                'id' => $e['id'], 'title' => $e['title'], 'duration' => $e['duration'],
                'url' => $e['source']['url'] ?? null, 'rights' => $e['rights']['status'] ?? null,
            ], $series['episodes'] ?? []),
            'blocks' => $programming['blocks'] ?? [],
            'viewers' => $viewers,
            'on_air' => is_file("$ws/channels/{$channel['slug']}/schedule.json"),
        ];
    }

    public static function addVideo(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'media.edit');
        $title = Input::string($body, 'title', 300);
        $url = Input::httpUrl(Input::string($body, 'url', 1000));
        $duration = $body['duration'] ?? null;
        if (!is_numeric($duration) || $duration < 10 || $duration > 43200) {
            throw new ApiError('Duration must be between 10 seconds and 12 hours.');
        }
        $rights = $body['rights_status'] ?? '';
        if (!in_array($rights, self::RIGHTS, true) || ($body['rights_attested'] ?? null) !== true) {
            throw new ApiError('Choose the rights basis and confirm you may broadcast this video.');
        }
        $source = self::source($url);
        $id = 'v-' . bin2hex(random_bytes(8));
        $episode = [
            'id' => $id, 'title' => $title, 'duration' => (int) round((float) $duration),
            'status' => 'approved', // the broadcaster's editorial decision; platform review is channels.review_state
            'source' => $source,
            'rights' => ['status' => $rights, 'notes' => Input::string($body, 'rights_notes', 1000, false)],
            'provenance' => [
                'source_url' => $url,
                'claimed_rights_holder' => Input::string($body, 'rights_holder', 200, false),
                'attested_by' => $user['email'],
                'attested_at' => gmdate('c'),
            ],
        ];

        // New media on an approved channel must be reviewed before it is public again.
        Db::run("UPDATE channels SET review_state = 'submitted' WHERE id = ? AND review_state = 'approved'", [$channel['id']]);
        Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $episode): void {
            $path = self::seriesPath($ws, $channel);
            $series = self::readJson($path) ?? ['schema_version' => 1, 'id' => $channel['slug'], 'title' => $channel['name'], 'episodes' => []];
            if (count($series['episodes']) >= self::MAX_EPISODES) {
                throw new ApiError('Video limit reached for this channel.', 403);
            }
            $episode['episode_number'] = count($series['episodes']) + 1;
            $series['episodes'][] = $episode;
            admin_atomic_write_json($path, $series);
            $catalogPath = "$ws/channels/{$channel['slug']}/catalog.json";
            $catalog = self::readJson($catalogPath) ?? ['schema_version' => 2, 'title' => $channel['name'], 'items' => []];
            $ref = "../../series/{$channel['slug']}/series.json";
            if (!in_array($ref, array_column($catalog['series'] ?? [], 'ref'), true)) {
                $catalog['series'][] = ['ref' => $ref];
                admin_atomic_write_json($catalogPath, $catalog);
            }
        });
        Audit::log('media.add', (int) $user['id'], (int) $channel['org_id'], "{$channel['public_id']}:$id");
        return ['id' => $id];
    }

    /** Provider metadata from a URL, without contacting it. */
    private static function source(string $url): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (preg_match('/(^|\.)(youtube\.com|youtu\.be)$/', $host)) {
            if (preg_match('#(?:youtu\.be/|[?&]v=|/embed/|/shorts/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])#', $url, $m) !== 1) {
                throw new ApiError('That YouTube link has no video id.');
            }
            return ['provider' => 'youtube', 'video_id' => $m[1], 'url' => "https://www.youtube.com/watch?v={$m[1]}"];
        }
        if (preg_match('/\.(mp4|m4v|webm)$/i', (string) parse_url($url, PHP_URL_PATH)) !== 1) {
            throw new ApiError('Use a YouTube link or a direct .mp4 or .webm file URL.');
        }
        return ['provider' => 'html5', 'url' => $url];
    }

    /** Replaces the recurring blocks, using the same validation as the operator UI. */
    public static function saveProgramming(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'schedule.edit');
        $blocks = $body['blocks'] ?? null;
        if (!is_array($blocks) || count($blocks) > self::MAX_BLOCKS) {
            throw new ApiError('blocks must be a list of at most ' . self::MAX_BLOCKS . '.');
        }
        $catalog = self::readJson(Orgs::workspace($channel['org_public_id']) . "/channels/{$channel['slug']}/catalog.json");
        $carried = array_column($catalog['series'] ?? [], 'ref');
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['series_id'] ?? null) || !in_array("../../series/{$block['series_id']}/series.json", $carried, true)
                || !is_string($block['id'] ?? null) || preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $block['id']) !== 1
                || !is_numeric($block['duration'] ?? null) || $block['duration'] < 300 || $block['duration'] > 86400) {
                throw new ApiError('Each block needs a simple id, a series this channel carries and a duration of 5 minutes to 24 hours.');
            }
        }
        return Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $blocks): array {
            $dir = "$ws/channels/{$channel['slug']}";
            if ($blocks === []) {
                @unlink("$dir/programming.json");
                return ['blocks' => []];
            }
            try {
                return channel_admin_save_programming(['channel_id' => $channel['slug'], 'blocks' => $blocks], "$ws/channels", "$ws/series");
            } catch (ChannelAdminValidationError $e) {
                throw new ApiError($e->getMessage());
            }
        });
    }

    /** With recurring blocks: runs channels/publish.php. Without: every video in
     *  order as one cycle, which the player repeats against the wall clock. */
    public static function publish(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'publish');
        RateLimit::hit('publish:' . $channel['org_id'], 60, 3600);
        $result = Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel): array {
            $dir = "$ws/channels/{$channel['slug']}";
            $series = self::readJson(self::seriesPath($ws, $channel));
            if (is_file("$dir/programming.json")) {
                $argv = channel_admin_build_publish_argv($channel['slug'], ['days' => 14]);
                $argv[] = "--channels-root=$ws/channels";
                // The publisher pins each block's episode list; re-snapshot it when
                // this channel's own videos changed, or new ones would never air.
                $own = self::seriesPath($ws, $channel);
                if (is_file($own) && (!is_file("$dir/schedule.json") || filemtime($own) >= filemtime("$dir/schedule.json"))) {
                    $argv[] = '--refresh-episode-set';
                }
                $run = admin_run_subprocess($argv);
                if ($run['exitCode'] !== 0) {
                    error_log('curtv publish: ' . $run['stderr']);
                    throw new ApiError('Publishing failed; check the programming blocks.');
                }
                return ['mode' => 'programmed'];
            }
            if (($series['episodes'] ?? []) === []) {
                throw new ApiError('Add at least one video first.');
            }
            $current = self::readJson("$dir/schedule.json");
            if ($current !== null && ($current['_studio'] ?? null) !== 'loop' && !isset($current['_publish'])) {
                // An imported, hand-built lineup: never replace it with a loop.
                throw new ApiError('This channel has an imported schedule. Add programming blocks to publish it.');
            }
            admin_atomic_write_json("$dir/schedule.json", self::loopSchedule($channel['name'], $series['episodes']));
            return ['mode' => 'loop'];
        });
        Audit::log('channel.publish', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
        return $result;
    }

    private static function loopSchedule(string $name, array $episodes): array
    {
        $items = [];
        $at = 0;
        foreach ($episodes as $e) {
            if (($e['status'] ?? null) !== 'approved') {
                continue;
            }
            $items[] = [
                'type' => 'video', 'id' => $e['id'], 'start' => $at, 'duration' => $e['duration'], 'title' => $e['title'],
                'media_url' => $e['source']['provider'] === 'html5' ? $e['source']['url'] : null,
                'source_url' => $e['source']['url'], 'source' => $e['source'],
            ];
            $at += $e['duration'];
        }
        return ['_studio' => 'loop', 'schema_version' => 2, 'channel' => $name, 'blocks' => [['block' => 1, 'type' => 'normal', 'duration' => $at, 'items' => $items]]];
    }
}
