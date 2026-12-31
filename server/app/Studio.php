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
    public const KINDS = ['program', 'bumper', 'station_id', 'promo', 'filler', 'advertisement'];
    private const HISTORY_KEPT = 20;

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
                'provider' => $e['source']['provider'] ?? null, 'status' => $e['status'] ?? null,
                'kind' => $e['kind'] ?? 'program', 'tags' => $e['tags'] ?? [], 'description' => $e['description'] ?? '',
            ], $series['episodes'] ?? []),
            'history' => self::history("$ws/channels/{$channel['slug']}"),
            'scheduled' => Db::all('SELECT id, publish_at, error FROM scheduled_publishes WHERE channel_id = ? AND done_at IS NULL ORDER BY publish_at', [$channel['id']]),
            'branding' => array_intersect_key(
                self::readJson("$ws/channels/{$channel['slug']}/meta.json") ?? [],
                array_flip(['name', 'description', 'category', 'tags', 'editorial_statement', 'programmer', 'logo', 'theme', 'regions', 'technical_requirements']),
            ),
            'blocks' => $programming['blocks'] ?? [],
            'viewers' => $viewers,
            'on_air' => is_file("$ws/channels/{$channel['slug']}/schedule.json"),
        ];
    }

    public static function addVideo(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'media.edit');
        $episode = self::episode($user, $body, $channel);
        self::append($user, $channel, [$episode]);
        return ['id' => $episode['id']];
    }

    /** Bulk add. Each entry needs its own rights basis and attestation; all or nothing. */
    public static function importVideos(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'media.edit');
        $videos = $body['videos'] ?? null;
        if (!is_array($videos) || $videos === [] || count($videos) > 200) {
            throw new ApiError('videos must be a list of 1 to 200 entries.');
        }
        $episodes = [];
        foreach (array_values($videos) as $i => $video) {
            try {
                $episodes[] = self::episode($user, is_array($video) ? $video : [], $channel);
            } catch (ApiError $e) {
                throw new ApiError('Entry ' . ($i + 1) . ': ' . $e->getMessage(), $e->status);
            }
        }
        self::append($user, $channel, $episodes);
        return ['added' => count($episodes)];
    }

    /** Lists the playable files of one Internet Archive item, for the broadcaster
     *  to choose from. Only archive.org is contacted. Being hosted there is not
     *  permission: the rights attestation is still required to add them. */
    public static function lookupArchive(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'media.edit');
        $org = Db::one('SELECT * FROM organizations WHERE id = ?', [$channel['org_id']]);
        RateLimit::hit('import:' . $org['id'], Orgs::limits($org)['imports_per_day'], 86400);
        $identifier = Input::string($body, 'identifier', 200);
        if (preg_match('#^(?:https://archive\.org/(?:details|metadata)/)?([A-Za-z0-9_.\-]+)/?$#', $identifier, $m) !== 1) {
            throw new ApiError('Give an archive.org item identifier or details URL.');
        }
        require_once __DIR__ . '/../../ia-import/src/ArchiveMetadataClient.php';
        $result = (new ArchiveMetadataClient(timeoutSeconds: 20))->fetchMany([$m[1]])[$m[1]] ?? null;
        $raw = $result['raw'] ?? null;
        if (!is_array($raw) || empty($raw['files'])) {
            throw new ApiError('That item could not be read from archive.org.', 502);
        }
        $files = [];
        foreach ($raw['files'] as $f) {
            $name = (string) ($f['name'] ?? '');
            if (preg_match('/\.(mp4|webm)$/i', $name) !== 1) {
                continue;
            }
            $length = (string) ($f['length'] ?? '');
            $seconds = str_contains($length, ':')
                ? array_reduce(explode(':', $length), static fn ($sum, $part) => $sum * 60 + (float) $part, 0)
                : (float) $length;
            $files[] = [
                'title' => (string) ($f['title'] ?? pathinfo($name, PATHINFO_FILENAME)),
                'url' => 'https://archive.org/download/' . rawurlencode($m[1]) . '/' . implode('/', array_map('rawurlencode', explode('/', $name))),
                'duration' => (int) round($seconds),
            ];
            if (count($files) >= 200) {
                break;
            }
        }
        return ['title' => (string) ($raw['metadata']['title'] ?? $m[1]), 'license' => (string) ($raw['metadata']['licenseurl'] ?? ''), 'files' => $files];
    }

    private static function duration(mixed $value): int
    {
        if (!is_numeric($value) || $value < 10 || $value > 43200) {
            throw new ApiError('Duration must be between 10 seconds and 12 hours.');
        }
        return (int) round((float) $value);
    }

    private static function tags(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $tags = [];
        foreach ($value as $tag) {
            $tag = is_string($tag) ? mb_substr(trim($tag), 0, 40) : '';
            if ($tag !== '') {
                $tags[mb_strtolower($tag)] = $tag;
            }
        }
        return array_slice(array_values($tags), 0, 20);
    }

    private static function kind(mixed $value): string
    {
        if (!in_array($value, self::KINDS, true)) {
            throw new ApiError('Unknown media type.');
        }
        return $value;
    }

    private static function episode(array $user, array $body, array $channel): array
    {
        $title = Input::string($body, 'title', 300);
        $asset = null;
        if (isset($body['asset'])) { // a file uploaded to managed storage
            $asset = is_string($body['asset'])
                ? Db::one("SELECT * FROM media_assets WHERE public_id = ? AND org_id = ? AND status = 'ready' AND parent_id IS NULL", [$body['asset'], $channel['org_id']])
                : null;
            if ($asset === null) {
                throw new ApiError('That file is not ready to use.', 404);
            }
            $url = "cloud://{$asset['public_id']}.{$asset['extension']}";
            $duration = self::duration($body['duration'] ?? $asset['duration']);
        } else {
            $url = Input::httpUrl(Input::string($body, 'url', 1000));
            $duration = self::duration($body['duration'] ?? null);
        }
        $rights = $body['rights_status'] ?? '';
        if (!in_array($rights, self::RIGHTS, true) || ($body['rights_attested'] ?? null) !== true) {
            throw new ApiError('Choose the rights basis and confirm you may broadcast this video.');
        }
        return [
            'id' => 'v-' . bin2hex(random_bytes(8)), 'title' => $title, 'duration' => $duration,
            'description' => Input::string($body, 'description', 2000, false),
            'kind' => self::kind($body['kind'] ?? 'program'),
            'tags' => self::tags($body['tags'] ?? []),
            'status' => 'approved', // the broadcaster's editorial decision; platform review is separate
            'source' => $asset !== null ? ['provider' => 'html5', 'url' => $url, 'asset_id' => $asset['public_id']]
                : Providers::source($url, ($body['live'] ?? false) === true),
            'rights' => ['status' => $rights, 'notes' => Input::string($body, 'rights_notes', 1000, false)],
            'provenance' => [
                'source_url' => $url,
                'claimed_rights_holder' => Input::string($body, 'rights_holder', 200, false),
                'attested_by' => $user['email'],
                'attested_at' => gmdate('c'),
            ],
        ];
    }

    /** New media on an approved channel must be reviewed before it is public again. */
    private static function delist(array $channel): void
    {
        Db::run("UPDATE channels SET review_state = 'submitted' WHERE id = ? AND review_state = 'approved'", [$channel['id']]);
    }

    private static function append(array $user, array $channel, array $new): void
    {
        foreach ($new as $episode) {
            if (Moderation::isBlocked((string) Moderation::key($episode['source']))) {
                throw new ApiError('That media was removed from CURTV and cannot be added.', 403);
            }
        }
        foreach ($new as $episode) {
            Moderation::registerOne((int) $channel['org_id'], $episode);
        }
        Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $new): void {
            $path = self::seriesPath($ws, $channel);
            $series = self::readJson($path) ?? ['schema_version' => 1, 'id' => $channel['slug'], 'title' => $channel['name'], 'episodes' => []];
            if (count($series['episodes']) + count($new) > self::MAX_EPISODES) {
                throw new ApiError('Video limit reached for this channel.', 403);
            }
            foreach ($new as $episode) {
                $episode['episode_number'] = count($series['episodes']) + 1;
                $series['episodes'][] = $episode;
            }
            admin_atomic_write_json($path, $series);
            $catalogPath = "$ws/channels/{$channel['slug']}/catalog.json";
            $catalog = self::readJson($catalogPath) ?? ['schema_version' => 2, 'title' => $channel['name'], 'items' => []];
            $ref = "../../series/{$channel['slug']}/series.json";
            if (!in_array($ref, array_column($catalog['series'] ?? [], 'ref'), true)) {
                $catalog['series'][] = ['ref' => $ref];
                admin_atomic_write_json($catalogPath, $catalog);
            }
        });
        foreach ($new as $episode) {
            Audit::log('media.add', (int) $user['id'], (int) $channel['org_id'], "{$channel['public_id']}:{$episode['id']}");
        }
    }

    /** Edits, enables/disables or deletes one or many videos. The media URL
     *  itself cannot change: delete and add, so it is reviewed as new media. */
    public static function updateVideos(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'media.edit');
        $ids = $body['video_ids'] ?? null;
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_EPISODES || array_filter($ids, 'is_string') !== $ids) {
            throw new ApiError('video_ids must list the videos to change.');
        }
        $delete = ($body['delete'] ?? false) === true;
        $changes = [];
        foreach (['title' => 300, 'description' => 2000] as $field => $max) {
            if (array_key_exists($field, $body)) {
                $changes[$field] = Input::string($body, $field, $max, $field === 'title');
            }
        }
        if (array_key_exists('duration', $body)) {
            $changes['duration'] = self::duration($body['duration']);
        }
        if (array_key_exists('tags', $body)) {
            $changes['tags'] = self::tags($body['tags']);
        }
        if (array_key_exists('kind', $body)) {
            $changes['kind'] = self::kind($body['kind']);
        }
        if (array_key_exists('status', $body)) {
            if (!in_array($body['status'], ['approved', 'disabled'], true)) {
                throw new ApiError('status must be approved or disabled.');
            }
            $changes['status'] = $body['status'];
        }
        $changed = Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $ids, $delete, $changes): int {
            $path = self::seriesPath($ws, $channel);
            $series = self::readJson($path) ?? ['episodes' => []];
            $wanted = array_flip($ids);
            $n = 0;
            $kept = [];
            foreach ($series['episodes'] as $e) {
                if (isset($wanted[$e['id']])) {
                    $n++;
                    if ($delete) {
                        continue;
                    }
                    $e = array_merge($e, $changes);
                }
                $kept[] = $e;
            }
            if ($n === 0) {
                throw new ApiError('No such video.', 404);
            }
            $series['episodes'] = $kept;
            admin_atomic_write_json($path, $series);
            return $n;
        });
        Audit::log($delete ? 'media.delete' : 'media.update', (int) $user['id'], (int) $channel['org_id'], "{$channel['public_id']}:$changed");
        return ['changed' => $changed];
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
                if (((int) (Orgs::plan($channel['plan'])['announcements_per_month'] ?? 0)) <= 0) {
                    $argv[] = '--no-announcer';
                }
                $run = admin_run_subprocess($argv);
                if ($run['exitCode'] !== 0) {
                    error_log('curtv publish: ' . $run['stderr']);
                    throw new ApiError('Publishing failed; check the programming blocks.');
                }
                self::snapshot($dir);
                $published = self::readJson("$dir/schedule.json");
                self::syncChannelAssets((int) $channel['id'], $published ?? []);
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
            $schedule = self::loopSchedule($channel['name'], $series['episodes']);
            if ($schedule['blocks'][0]['items'] === []) {
                throw new ApiError('Every video is disabled.');
            }
            admin_atomic_write_json("$dir/schedule.json", $schedule);
            self::snapshot($dir);
            self::syncChannelAssets((int) $channel['id'], $schedule);
            return ['mode' => 'loop'];
        });
        Audit::log('channel.publish', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
        return $result;
    }

    /** Indexes every managed-storage asset ID referenced in a channel's schedule.json
     *  so media.php can authorize playback in O(1) without reading schedule.json. */
    public static function syncChannelAssets(int $channelId, array $schedule): void
    {
        $assets = [];
        array_walk_recursive($schedule, static function ($value, $key) use (&$assets): void {
            if (!is_string($value)) {
                return;
            }
            if ($key === 'asset_id' && preg_match('/^[0-9a-f]{32}$/', $value) === 1) {
                $assets[$value] = true;
            } elseif (preg_match_all('#cloud://([0-9a-f]{32})\.[a-z0-9]{2,5}#i', $value, $matches) > 0) {
                foreach ($matches[1] as $id) {
                    $assets[strtolower($id)] = true;
                }
            }
        });
        Db::transaction(static function () use ($channelId, $assets): void {
            Db::run('DELETE FROM channel_assets WHERE channel_id = ?', [$channelId]);
            foreach (array_keys($assets) as $assetId) {
                Db::run('INSERT IGNORE INTO channel_assets (channel_id, asset_public_id) VALUES (?, ?)', [$channelId, $assetId]);
            }
            Db::run('UPDATE channels SET assets_indexed = 1 WHERE id = ?', [$channelId]);
        });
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
                'media_url' => Providers::mediaUrl($e['source']), 'source_url' => $e['source']['url'], 'source' => $e['source'],
            ];
            $at += $e['duration'];
        }
        return ['_studio' => 'loop', 'schema_version' => 2, 'channel' => $name, 'blocks' => [['block' => 1, 'type' => 'normal', 'duration' => $at, 'items' => $items]]];
    }

    public static function snapshot(string $dir): void
    {
        if (!is_dir("$dir/history")) {
            mkdir("$dir/history", 0770);
        }
        copy("$dir/schedule.json", "$dir/history/" . time() . '-' . bin2hex(random_bytes(3)) . '.json');
        $all = glob("$dir/history/*.json") ?: [];
        sort($all);
        foreach (array_slice($all, 0, max(0, count($all) - self::HISTORY_KEPT)) as $old) {
            unlink($old);
        }
    }

    private static function history(string $dir): array
    {
        $all = glob("$dir/history/*.json") ?: [];
        rsort($all);
        return array_map(static fn (string $f) => ['version' => basename($f, '.json'), 'published_at' => (int) basename($f)], $all);
    }

    public static function rollback(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'publish');
        $version = $body['version'] ?? null;
        if (!is_string($version) || preg_match('/^\d+-[0-9a-f]{6}$/', $version) !== 1) {
            throw new ApiError('Unknown version.', 404);
        }
        $schedule = Orgs::withLock($channel['org_public_id'], static function (string $ws) use ($channel, $version): array {
            $dir = "$ws/channels/{$channel['slug']}";
            $schedule = self::readJson("$dir/history/$version.json") ?? throw new ApiError('Unknown version.', 404);
            admin_atomic_write_json("$dir/schedule.json", $schedule);
            return $schedule;
        });
        self::syncChannelAssets((int) $channel['id'], $schedule);
        Audit::log('channel.rollback', (int) $user['id'], (int) $channel['org_id'], "{$channel['public_id']}:$version");
        return ['version' => $version];
    }

    /** Queues a publish for later; server/tools/cron.php runs it. */
    public static function schedulePublish(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'publish');
        $at = strtotime((string) Input::string($body, 'publish_at', 40));
        if ($at === false || $at < time() + 60 || $at > time() + 90 * 86400) {
            throw new ApiError('Choose a time between one minute and 90 days from now (include a timezone).');
        }
        if ((int) Db::one('SELECT COUNT(*) AS n FROM scheduled_publishes WHERE channel_id = ? AND done_at IS NULL', [$channel['id']])['n'] >= 10) {
            throw new ApiError('Too many pending publishes.', 403);
        }
        Db::run('INSERT INTO scheduled_publishes (channel_id, created_by, publish_at) VALUES (?, ?, ?)', [$channel['id'], $user['id'], $at]);
        Audit::log('channel.publish_scheduled', (int) $user['id'], (int) $channel['org_id'], $channel['public_id']);
        return ['id' => Db::lastId(), 'publish_at' => $at];
    }

    public static function cancelPublish(array $user, array $body): void
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'publish');
        Db::run('DELETE FROM scheduled_publishes WHERE id = ? AND channel_id = ? AND done_at IS NULL', [(int) ($body['id'] ?? 0), $channel['id']]);
    }

    /** Run from cron. Permission is re-checked as the person who queued it. */
    public static function runDuePublishes(): int
    {
        $due = Db::all(
            'SELECT p.id, p.created_by, c.public_id FROM scheduled_publishes p JOIN channels c ON c.id = p.channel_id WHERE p.done_at IS NULL AND p.publish_at <= ? ORDER BY p.publish_at LIMIT 50',
            [time()],
        );
        foreach ($due as $job) {
            // Claim first so overlapping cron runs do not publish twice.
            if (Db::run('UPDATE scheduled_publishes SET done_at = ? WHERE id = ? AND done_at IS NULL', [time(), $job['id']])->rowCount() !== 1) {
                continue;
            }
            try {
                $user = Db::one('SELECT * FROM users WHERE id = ? AND disabled_at IS NULL', [$job['created_by']])
                    ?? throw new ApiError('The account that queued this publish is disabled.');
                self::publish($user, ['channel_id' => $job['public_id']]);
            } catch (Throwable $e) {
                Db::run('UPDATE scheduled_publishes SET error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 250), $job['id']]);
                error_log('curtv scheduled publish: ' . $e->getMessage());
            }
        }
        return count($due);
    }

    /** Overlaps and gaps in the recurring blocks. */
    public static function checkSchedule(array $user, array $body): array
    {
        $channel = Channels::authorize($user, $body['channel_id'] ?? null, 'schedule.edit');
        $programming = self::readJson(Orgs::workspace($channel['org_public_id']) . "/channels/{$channel['slug']}/programming.json");
        return ScheduleCheck::analyze($programming['blocks'] ?? []);
    }

    /** Copies the recurring blocks (and the series they use) between two channels of one organization. */
    public static function copyProgramming(array $user, array $body): array
    {
        $to = Channels::authorize($user, $body['channel_id'] ?? null, 'schedule.edit');
        $from = Channels::authorize($user, $body['from_channel_id'] ?? null, 'channel.view');
        if ($to['org_id'] !== $from['org_id'] || $to['id'] === $from['id']) {
            throw new ApiError('Choose another channel of the same organization.');
        }
        self::delist($to);
        $blocks = Orgs::withLock($to['org_public_id'], static function (string $ws) use ($from, $to): int {
            $source = self::readJson("$ws/channels/{$from['slug']}/programming.json") ?? throw new ApiError('That channel has no recurring blocks.');
            $catalogPath = "$ws/channels/{$to['slug']}/catalog.json";
            $catalog = self::readJson($catalogPath) ?? ['schema_version' => 2, 'title' => $to['name'], 'items' => []];
            foreach (array_unique(array_column($source['blocks'], 'series_id')) as $seriesId) {
                $ref = "../../series/$seriesId/series.json";
                if (!in_array($ref, array_column($catalog['series'] ?? [], 'ref'), true)) {
                    $catalog['series'][] = ['ref' => $ref];
                }
            }
            admin_atomic_write_json($catalogPath, $catalog);
            admin_atomic_write_json("$ws/channels/{$to['slug']}/programming.json", $source);
            return count($source['blocks']);
        });
        return ['blocks' => $blocks];
    }
}
