<?php
declare(strict_types=1);

umask(0002); // new files 664 / dirs 775 (dirs are setgid www-data): the web server and the CLI user both write these trees

// server/channel-admin.php
//
// Backend for the admin UI's channel/programming management view
// (scheduler/js/components/cf-channel-admin.js). Scans channels/*/meta.json
// (never hardcodes which channels exist), lets an editor edit a channel's
// catalog.json series references and programming.json recurring blocks,
// and can trigger channels/publish.php (dry-run preview or a real
// publish) as a subprocess.
//
// See server/lib/AdminSupport.php for the shared access-control hook
// (platform administrators only), id/path whitelisting, and
// the safe (argv-array, never shell-string) subprocess runner.
//
// GET  ?action=list                                          -> every channel + its catalog series refs + programming blocks
// POST {action:"save_catalog", channel_id, series_ids}        -> rewrites catalog.json's "series" array
// POST {action:"save_programming", channel_id, blocks}        -> rewrites programming.json's "blocks" array
// POST {action:"publish", channel_id, dry_run, days?,
//       window_start?, window_timezone?}                      -> channels/publish.php
// POST {action:"preview_schedule", channel_id, days?,
//       window_start?, window_timezone?}                      -> compiles the SAVED programming in a throwaway
//                                                                copy of the channel and returns the resulting
//                                                                schedule.json (never touches the real files)

require_once __DIR__ . '/lib/AdminSupport.php';
require_once __DIR__ . '/../channels/publish/src/Recurrence.php';
require_once __DIR__ . '/../channels/publish/src/EpisodePacker.php';
require_once __DIR__ . '/../channels/publish/src/BoundaryResolver.php';

final class ChannelAdminValidationError extends RuntimeException
{
}

const CHANNEL_ADMIN_FREQUENCIES = ['daily', 'weekly', 'monthly'];
const CHANNEL_ADMIN_WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

/** @return list<array<string,mixed>> */
function channel_admin_list(string $channelsDir = ADMIN_CHANNELS_DIR, string $seriesDir = ADMIN_SERIES_DIR): array
{
    $out = [];
    foreach (admin_list_channel_dirs($channelsDir) as $id => $dir) {
        $meta = is_file("$dir/meta.json") ? json_decode((string) file_get_contents("$dir/meta.json"), true) : null;
        $meta = is_array($meta) ? $meta : [];
        $catalog = is_file("$dir/catalog.json") ? json_decode((string) file_get_contents("$dir/catalog.json"), true) : null;
        $programmingPath = "$dir/programming.json";
        $programming = is_file($programmingPath) ? json_decode((string) file_get_contents($programmingPath), true) : null;

        $seriesRefs = [];
        foreach (is_array($catalog['series'] ?? null) ? $catalog['series'] : [] as $entry) {
            $ref = is_array($entry) && is_string($entry['ref'] ?? null) ? $entry['ref'] : null;
            // Display-only extraction of the id from the conventional
            // "../../series/<id>/series.json" shape -- path *resolution*
            // (and its safety rules) belongs to CatalogResolver.php, not
            // this endpoint; this is purely "what id to show/preselect".
            $seriesId = null;
            if ($ref !== null && preg_match('#series/([a-z0-9][a-z0-9-]*)/series\.json$#', $ref, $m) === 1) {
                $seriesId = $m[1];
            }
            $seriesRefs[] = ['ref' => $ref, 'series_id' => $seriesId, 'known' => $seriesId !== null && admin_existing_series_path($seriesId, $seriesDir) !== null];
        }

        $out[] = [
            'id' => $id,
            'name' => is_string($meta['name'] ?? null) ? $meta['name'] : $id,
            'description' => $meta['description'] ?? null,
            'number' => $meta['number'] ?? null,
            'hidden' => (bool) ($meta['hidden'] ?? false),
            'series_refs' => $seriesRefs,
            'programming_blocks' => is_array($programming['blocks'] ?? null) ? $programming['blocks'] : [],
            'has_programming' => $programming !== null,
        ];
    }
    return $out;
}

/** @return array{series_ids: list<string>} */
function channel_admin_save_catalog(array $body, string $channelsDir = ADMIN_CHANNELS_DIR, string $seriesDir = ADMIN_SERIES_DIR): array
{
    $channelId = $body['channel_id'] ?? null;
    $dir = admin_existing_channel_dir($channelId, $channelsDir);
    if ($dir === null) {
        throw new ChannelAdminValidationError('Unknown or invalid channel_id.');
    }
    $seriesIds = $body['series_ids'] ?? null;
    if (!is_array($seriesIds)) {
        throw new ChannelAdminValidationError('series_ids must be an array.');
    }

    $seen = [];
    $refs = [];
    foreach ($seriesIds as $sid) {
        if (admin_existing_series_path($sid, $seriesDir) === null) {
            throw new ChannelAdminValidationError('Unknown or invalid series id: ' . json_encode($sid));
        }
        if (isset($seen[$sid])) {
            throw new ChannelAdminValidationError("Duplicate series id in the list: \"$sid\".");
        }
        $seen[$sid] = true;
        // Same relative-path convention as the rest of this project's
        // catalog.json files (two directories up from channels/<id>/
        // catalog.json to the repo root, then into series/<id>/) --
        // resolved and safety-checked again by CatalogResolver.php
        // whenever anything actually reads this file; this endpoint only
        // ever writes a ref to a series it has already independently
        // verified exists, in the exact conventional shape.
        $refs[] = ['ref' => "../../series/$sid/series.json"];
    }

    $catalogPath = "$dir/catalog.json";
    $catalog = is_file($catalogPath) ? json_decode((string) file_get_contents($catalogPath), true) : null;
    $catalog = is_array($catalog) ? $catalog : ['schema_version' => 2, 'title' => $channelId, 'items' => []];
    $catalog['series'] = $refs;
    admin_atomic_write_json($catalogPath, $catalog);

    return ['series_ids' => array_values($seriesIds)];
}

/** Validates one programming block's shape without writing anything --
 *  reuses channels/publish/src/Recurrence.php's own validation by
 *  actually attempting a (tiny, one-day, discarded) occurrence
 *  computation, so the exact same rules publish.php itself enforces
 *  can't drift out of sync with what this endpoint accepts. Throws
 *  ChannelAdminValidationError with a clear message on any problem. */
function channel_admin_validate_block(mixed $block, string $seriesDir = ADMIN_SERIES_DIR): array
{
    if (!is_array($block)) {
        throw new ChannelAdminValidationError('Each block must be an object.');
    }
    $id = $block['id'] ?? null;
    if (!is_string($id) || preg_match('/^[a-z0-9][a-z0-9_-]{0,60}$/', $id) !== 1) {
        throw new ChannelAdminValidationError('Each block needs a simple "id" (lowercase letters, digits, dashes, underscores; max 61 chars).');
    }
    if (($block['type'] ?? null) !== 'series') {
        throw new ChannelAdminValidationError("block \"$id\": \"type\" must be \"series\".");
    }
    $seriesId = $block['series_id'] ?? null;
    if (admin_existing_series_path($seriesId, $seriesDir) === null) {
        throw new ChannelAdminValidationError("block \"$id\": unknown or invalid series_id " . json_encode($seriesId) . '.');
    }
    $duration = $block['duration'] ?? null;
    if (!is_int($duration) && !is_float($duration) || $duration <= 0) {
        throw new ChannelAdminValidationError("block \"$id\": \"duration\" must be a positive number of seconds.");
    }
    $rotation = $block['rotation'] ?? null;
    if (!is_array($rotation) || ($rotation['mode'] ?? 'sequential') !== 'sequential') {
        throw new ChannelAdminValidationError("block \"$id\": rotation.mode must be \"sequential\" (the only mode implemented).");
    }
    if (!is_bool($rotation['loop'] ?? null)) {
        throw new ChannelAdminValidationError("block \"$id\": rotation.loop must be true or false.");
    }
    $anchorDate = $rotation['anchor_date'] ?? null;
    if (!is_string($anchorDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchorDate)) {
        throw new ChannelAdminValidationError("block \"$id\": rotation.anchor_date must be \"YYYY-MM-DD\".");
    }

    $recurrence = $block['recurrence'] ?? null;
    if (!is_array($recurrence) || !in_array($recurrence['frequency'] ?? null, CHANNEL_ADMIN_FREQUENCIES, true)) {
        throw new ChannelAdminValidationError("block \"$id\": recurrence.frequency must be one of: " . implode(', ', CHANNEL_ADMIN_FREQUENCIES));
    }
    if ($recurrence['frequency'] === 'weekly' && !in_array($recurrence['weekday'] ?? null, CHANNEL_ADMIN_WEEKDAYS, true)) {
        throw new ChannelAdminValidationError("block \"$id\": recurrence.weekday must be one of: " . implode(', ', CHANNEL_ADMIN_WEEKDAYS));
    }
    if ($recurrence['frequency'] === 'monthly') {
        $dom = $recurrence['day_of_month'] ?? null;
        if (!is_int($dom) || $dom < 1 || $dom > 31) {
            throw new ChannelAdminValidationError("block \"$id\": recurrence.day_of_month must be an integer 1..31.");
        }
    }

    try {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        Recurrence::occurrences($recurrence, $anchorDate, $now, $now->modify('+1 day'));
    } catch (Throwable $e) {
        throw new ChannelAdminValidationError("block \"$id\": " . $e->getMessage());
    }

    // Both optional (Phases 1-3): validated the exact same way publish.php
    // itself validates them (EpisodePacker::normalizeConfig / BoundaryResolver::
    // normalizeBoundary, not a reimplementation of their rules), so this
    // endpoint's acceptance criteria cannot drift out of sync with what a real
    // publish would actually do with the same block.
    if (isset($block['packing'])) {
        if (!is_array($block['packing'])) {
            throw new ChannelAdminValidationError("block \"$id\": \"packing\" must be an object.");
        }
        try {
            EpisodePacker::normalizeConfig($block['packing'], $id);
        } catch (Throwable $e) {
            throw new ChannelAdminValidationError($e->getMessage());
        }
    }
    if (isset($block['boundary'])) {
        if (!is_array($block['boundary'])) {
            throw new ChannelAdminValidationError("block \"$id\": \"boundary\" must be an object.");
        }
        try {
            BoundaryResolver::normalizeBoundary($block['boundary'], $id);
        } catch (Throwable $e) {
            throw new ChannelAdminValidationError($e->getMessage());
        }
    }

    return $block;
}

/** @return array{blocks: list<array<string,mixed>>} */
function channel_admin_save_programming(array $body, string $channelsDir = ADMIN_CHANNELS_DIR, string $seriesDir = ADMIN_SERIES_DIR): array
{
    $channelId = $body['channel_id'] ?? null;
    $dir = admin_existing_channel_dir($channelId, $channelsDir);
    if ($dir === null) {
        throw new ChannelAdminValidationError('Unknown or invalid channel_id.');
    }
    $blocks = $body['blocks'] ?? null;
    if (!is_array($blocks)) {
        throw new ChannelAdminValidationError('blocks must be an array.');
    }

    $seenIds = [];
    $validated = [];
    foreach ($blocks as $block) {
        $validated[] = $block = channel_admin_validate_block($block, $seriesDir);
        if (isset($seenIds[$block['id']])) {
            throw new ChannelAdminValidationError("Duplicate block id: \"{$block['id']}\".");
        }
        $seenIds[$block['id']] = true;
    }

    $programmingPath = "$dir/programming.json";
    $programming = is_file($programmingPath) ? json_decode((string) file_get_contents($programmingPath), true) : null;
    $programming = is_array($programming) ? $programming : ['schema_version' => 1];
    $programming['blocks'] = $validated;
    admin_atomic_write_json($programmingPath, $programming);

    return ['blocks' => $validated];
}

/** @return list<string> */
function channel_admin_build_publish_argv(string $channelId, array $body): array
{
    $argv = [admin_php_binary(), ADMIN_ROOT . '/channels/publish.php', $channelId];

    $days = $body['days'] ?? null;
    if ($days !== null) {
        if (!is_int($days) && !(is_string($days) && ctype_digit($days))) {
            throw new ChannelAdminValidationError('days must be a positive integer.');
        }
        $days = (int) $days;
        if ($days < 1 || $days > 365) {
            throw new ChannelAdminValidationError('days must be between 1 and 365.');
        }
        $argv[] = "--days=$days";
    }

    $windowStart = $body['window_start'] ?? null;
    if ($windowStart !== null) {
        if (!is_string($windowStart) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $windowStart)) {
            throw new ChannelAdminValidationError('window_start must be "YYYY-MM-DD".');
        }
        $argv[] = "--window-start=$windowStart";
    }

    $windowTimezone = $body['window_timezone'] ?? null;
    if ($windowTimezone !== null) {
        if (!is_string($windowTimezone)) {
            throw new ChannelAdminValidationError('window_timezone must be a string.');
        }
        try {
            new DateTimeZone($windowTimezone);
        } catch (Throwable) {
            throw new ChannelAdminValidationError("\"$windowTimezone\" is not a valid IANA timezone.");
        }
        $argv[] = "--window-timezone=$windowTimezone";
    }

    $argv[] = '--verbose';
    if (!empty($body['dry_run'])) {
        $argv[] = '--dry-run';
    }
    return $argv;
}

/** @return array{exitCode:int, stdout:string, stderr:string, dry_run:bool} */
function channel_admin_publish(array $body, string $channelsDir = ADMIN_CHANNELS_DIR, bool $inWorkspace = false, bool $noAnnouncer = false): array
{
    $channelId = $body['channel_id'] ?? null;
    $dir = admin_existing_channel_dir($channelId, $channelsDir);
    if ($dir === null) {
        throw new ChannelAdminValidationError('Unknown or invalid channel_id.');
    }
    if (!is_file("$dir/programming.json")) {
        throw new ChannelAdminValidationError('This channel has no programming.json yet -- add at least one recurring block first.');
    }
    $dryRun = !empty($body['dry_run']);
    $argv = channel_admin_build_publish_argv((string) $channelId, $body);
    if ($inWorkspace) {
        $argv[] = "--channels-root=$channelsDir";
    }
    if ($noAnnouncer) {
        $argv[] = '--no-announcer';
    }
    $result = admin_run_subprocess($argv);
    return ['dry_run' => $dryRun] + $result;
}

/** Recursively deletes a directory tree WITHOUT ever following a symlink
 *  (a symlink is unlinked, never descended into). */
function channel_admin_rm_tree(string $dir): void
{
    if (is_link($dir) || is_file($dir)) {
        @unlink($dir);
        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            channel_admin_rm_tree("$dir/$entry");
        }
    }
    @rmdir($dir);
}

function channel_admin_copy_tree(string $src, string $dst): void
{
    mkdir($dst, 0700, true);
    foreach (scandir($src) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (is_dir("$src/$entry") && !is_link("$src/$entry")) {
            channel_admin_copy_tree("$src/$entry", "$dst/$entry");
        } elseif (is_file("$src/$entry")) {
            copy("$src/$entry", "$dst/$entry");
        }
    }
}

/** Compiles a channel's CURRENT saved programming.json into a throwaway
 *  copy of the channel and returns the schedule.json that a real publish
 *  would write -- the data behind the Broadcast Schedule screen's "Compile
 *  Preview" / "Schedule Changes". It is a real run of channels/publish.php
 *  (so it can never drift from what publishing does), pointed at a temp
 *  `--channels-root`:
 *
 *   - episode-set pins (`.publish/`) and rotation state are COPIED, so the
 *     preview rotates exactly like the real next publish, while the real
 *     pins are never modified;
 *   - `announcer.json` (the announcer's single opt-in gate) and every
 *     announcements file are deliberately NOT copied, so the preview can
 *     never enqueue announcer work;
 *   - `series/` is a symlink to the real (read-only here) series tree, and
 *     the whole temp tree is deleted afterwards without following it.
 *
 *  @return array{exitCode:int, stdout:string, stderr:string, schedule:?array<string,mixed>} */
function channel_admin_preview_schedule(array $body, string $channelsDir = ADMIN_CHANNELS_DIR): array
{
    $channelId = $body['channel_id'] ?? null;
    $dir = admin_existing_channel_dir($channelId, $channelsDir);
    if ($dir === null) {
        throw new ChannelAdminValidationError('Unknown or invalid channel_id.');
    }
    if (!is_file("$dir/programming.json")) {
        throw new ChannelAdminValidationError('This channel has no programming.json yet -- add at least one recurring block first.');
    }
    // Same validation and argv as a real publish; then force a real (non-dry)
    // compile into the temp tree and drop --verbose (the listing is huge and
    // the structured schedule is what the UI wants).
    $argv = channel_admin_build_publish_argv((string) $channelId, ['dry_run' => false] + $body);
    $argv = array_values(array_filter($argv, static fn (string $a): bool => $a !== '--verbose' && $a !== '--dry-run'));

    $tmp = rtrim(sys_get_temp_dir(), '/') . '/cf-preview-' . bin2hex(random_bytes(6));
    try {
        $tmpChannel = "$tmp/channels/$channelId";
        mkdir($tmpChannel, 0700, true);
        $seriesDir = dirname($channelsDir) . '/series';
        if (is_dir($seriesDir) && !@symlink($seriesDir, "$tmp/series")) {
            throw new RuntimeException('Could not prepare the preview workspace.');
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || is_link("$dir/$entry")) {
                continue;
            }
            if (is_dir("$dir/$entry")) {
                if ($entry === '.publish') {
                    channel_admin_copy_tree("$dir/$entry", "$tmpChannel/$entry");
                }
            } elseif (
                $entry !== 'announcer.json'
                && !str_starts_with($entry, 'announcements.json')
                && !preg_match('/\.(bak|lock)$/', $entry)
            ) {
                copy("$dir/$entry", "$tmpChannel/$entry");
            }
        }
        $argv[] = "--channels-root=$tmp/channels";
        $result = admin_run_subprocess($argv);
        $schedule = null;
        if ($result['exitCode'] === 0 && is_file("$tmpChannel/schedule.json")) {
            $decoded = json_decode((string) file_get_contents("$tmpChannel/schedule.json"), true);
            $schedule = is_array($decoded) ? $decoded : null;
        }
        return $result + ['schedule' => $schedule];
    } finally {
        channel_admin_rm_tree($tmp);
    }
}

// ---------------------------------------------------------------------
// HTTP dispatch -- runs only when actually serving a web request, never
// when this file is `require`d by the test suite (SAPI is "cli" there).
// ---------------------------------------------------------------------
if (admin_is_entry_script(__FILE__)) {
    $ctx = admin_require_auth([
        'list' => 'channel.view', 'save_catalog' => 'media.edit', 'save_programming' => 'schedule.edit',
        'publish' => 'publish', 'preview_schedule' => 'schedule.edit',
    ]);

    try {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $action = $_GET['action'] ?? null;
            if ($action === 'list') {
                $channels = channel_admin_list($ctx['channels'], $ctx['series']);
                if ($ctx['org'] !== null) {
                    $rows = Db::all('SELECT slug, public_id FROM channels WHERE org_id = ?', [$ctx['org']['id']]);
                    $bySlug = [];
                    foreach ($rows as $row) {
                        $bySlug[$row['slug']] = 't-' . $row['public_id'];
                    }
                    foreach ($channels as &$ch) {
                        if (isset($bySlug[$ch['id']])) {
                            $ch['watch_key'] = $bySlug[$ch['id']];
                        }
                    }
                    unset($ch);
                }
                admin_json_response(200, ['ok' => true, 'channels' => $channels]);
            }
            admin_json_response(400, ['ok' => false, 'error' => 'Unknown GET action.']);
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $body = admin_read_json_body();
            $action = $body['action'] ?? null;
            if ($ctx['org'] === null) {
                $result = match ($action) {
                    'save_catalog' => channel_admin_save_catalog($body, $ctx['channels'], $ctx['series']),
                    'save_programming' => channel_admin_save_programming($body, $ctx['channels'], $ctx['series']),
                    'publish' => channel_admin_publish($body, $ctx['channels'], false),
                    'preview_schedule' => channel_admin_preview_schedule($body, $ctx['channels']),
                    default => throw new ChannelAdminValidationError('Unknown action.'),
                };
                admin_json_response(200, ['ok' => true] + $result);
            }

            $org = $ctx['org'];
            $user = $ctx['user'];
            $result = Orgs::withLock($org['public_id'], static function () use ($action, $body, $ctx, $org, $user): array {
                if ($action === 'save_catalog') {
                    $res = channel_admin_save_catalog($body, $ctx['channels'], $ctx['series']);
                    Audit::log('channel.save_catalog', (int) $user['id'], (int) $org['id'], (string) ($body['channel_id'] ?? ''));
                    return $res;
                }
                if ($action === 'save_programming') {
                    $channelDir = admin_existing_channel_dir($body['channel_id'] ?? null, $ctx['channels']);
                    if ($channelDir === null) {
                        throw new ChannelAdminValidationError('Unknown or invalid channel_id.');
                    }
                    $blocks = $body['blocks'] ?? null;
                    if (!is_array($blocks) || count($blocks) > 24) {
                        throw new ChannelAdminValidationError('blocks must be a list of at most 24.');
                    }
                    $catalog = is_file("$channelDir/catalog.json") ? json_decode((string) file_get_contents("$channelDir/catalog.json"), true) : [];
                    $carried = array_column(is_array($catalog['series'] ?? null) ? $catalog['series'] : [], 'ref');
                    foreach ($blocks as $block) {
                        if (!is_array($block)
                            || !is_string($block['id'] ?? null) || preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $block['id']) !== 1
                            || !is_string($block['series_id'] ?? null) || !in_array("../../series/{$block['series_id']}/series.json", $carried, true)
                            || !is_numeric($block['duration'] ?? null) || $block['duration'] < 300 || $block['duration'] > 86400) {
                            throw new ChannelAdminValidationError('Each block needs a simple id, a series this channel carries, and a duration of 5 minutes to 24 hours.');
                        }
                    }
                    $res = channel_admin_save_programming($body, $ctx['channels'], $ctx['series']);
                    Audit::log('channel.save_programming', (int) $user['id'], (int) $org['id'], (string) ($body['channel_id'] ?? ''));
                    return $res;
                }
                if ($action === 'publish') {
                    $dryRun = !empty($body['dry_run']);
                    if (!$dryRun) {
                        RateLimit::hit('publish:' . $org['id'], 60, 3600);
                    }
                    $noAnnouncer = ((int) (Orgs::limits($org)['announcements_per_month'] ?? 0)) <= 0;
                    $res = channel_admin_publish($body, $ctx['channels'], true, $noAnnouncer);
                    if (!$dryRun && $res['exitCode'] === 0) {
                        $channelDir = admin_existing_channel_dir($body['channel_id'] ?? null, $ctx['channels']);
                        if ($channelDir !== null && is_file("$channelDir/schedule.json")) {
                            require_once __DIR__ . '/app/Moderation.php';
                            require_once __DIR__ . '/app/Providers.php';
                            require_once __DIR__ . '/app/Studio.php';
                            Studio::snapshot($channelDir);
                            $chRow = Db::one('SELECT id FROM channels WHERE org_id = ? AND slug = ?', [$org['id'], $body['channel_id']]);
                            if ($chRow !== null) {
                                $schedule = json_decode((string) file_get_contents("$channelDir/schedule.json"), true);
                                Studio::syncChannelAssets((int) $chRow['id'], is_array($schedule) ? $schedule : []);
                            }
                        }
                        Audit::log('channel.publish', (int) $user['id'], (int) $org['id'], (string) ($body['channel_id'] ?? ''));
                    }
                    return $res;
                }
                if ($action === 'preview_schedule') {
                    return channel_admin_preview_schedule($body, $ctx['channels']);
                }
                throw new ChannelAdminValidationError('Unknown action.');
            });
            admin_json_response(200, ['ok' => true] + StudioContext::scrub($result));
        }

        admin_json_response(405, ['ok' => false, 'error' => 'GET or POST only.']);
    } catch (ChannelAdminValidationError $e) {
        admin_json_response(400, ['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        admin_internal_error($e);
    }
}
