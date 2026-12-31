#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// channels/ustv/build-schedule.php
//
// Converts ../../playlist.json -- the recurring, Drive-backed schedule
// sync-player.html already plays -- into this channel's schedule.json, so
// the same lineup shows up in the channel guide and watch.html too.
//
// No new provider/adapter needed: server/download-cache.php keeps the
// currently/next-airing Drive file as a plain, local, seekable mp4 in
// ../../cache/<driveFileId>.mp4 (see its remux step), so by the time a
// viewer tunes in here it's just another direct-file URL and plays through
// the existing Html5PlayerAdapter exactly like an archive.org file would --
// same as every other html5-provider channel (see channels/player-
// adapters.js's resolveProvider()).
//
// This channel's 24h cycle is anchored in meta.json ("anchor") to a
// Pacific-time midnight, matching playlist.json's own "timezone":
// "America/Los_Angeles" and startSec-since-local-midnight entries. Like
// every other anchor-based channel here, that offset isn't DST-corrected
// going forward (see broadcast.js's locate()) -- re-anchor meta.json if a
// DST change ever drifts this channel's clock by an hour.
//
// Re-run this (`php channels/ustv/build-schedule.php`) whenever
// playlist.json's lineup changes.

require_once __DIR__ . '/../../server/lib/JsonFile.php';

const ROOT = __DIR__ . '/../..';
const PLAYLIST_PATH = ROOT . '/playlist.json';
const OUTPUT_PATH = __DIR__ . '/schedule.json';
const DRIVE_FILE_ID_PATTERN = '/^[A-Za-z0-9_-]{10,128}$/';

function main(): int
{
    $playlist = JsonFile::read(PLAYLIST_PATH);
    if (!is_array($playlist) || empty($playlist['recurring']) || !is_array($playlist['entries'] ?? null)) {
        fwrite(STDERR, "playlist.json must be the recurring {\"entries\": [...]} format.\n");
        return 1;
    }

    $entries = $playlist['entries'];
    usort($entries, static fn(array $a, array $b): int => $a['startSec'] <=> $b['startSec']);

    // Group consecutive entries into one block per distinct show (e.g. all
    // twelve "Midnight Movies (n/12)" parts) -- purely cosmetic, since
    // buildTimeline() in broadcast.js flattens every block back into one
    // flat, sorted list regardless, but it keeps schedule.json readable and
    // matches how ia-import/youtube-import group theirs.
    $blocks = [];
    $show = null;
    $blockStart = 0;
    $prevEnd = null;
    foreach ($entries as $entry) {
        $title = (string) ($entry['title'] ?? $entry['id']);
        $name = preg_replace('/\s*\(\d+\/\d+\)\s*$/', '', $title) ?? $title;
        $startSec = (int) $entry['startSec'];
        $endSec = (int) $entry['endSec'];
        if ($endSec <= $startSec) {
            fwrite(STDERR, "Skipping \"{$title}\": endSec must be after startSec.\n");
            continue;
        }
        $fileId = $entry['driveFileId'] ?? null;
        if (!is_string($fileId) || preg_match(DRIVE_FILE_ID_PATTERN, $fileId) !== 1) {
            fwrite(STDERR, "Skipping \"{$title}\": missing or invalid driveFileId.\n");
            continue;
        }
        if ($show === null || $show !== $name) {
            if ($prevEnd === null && $startSec > 0) {
                $blocks[] = [
                    'show' => 'Gap',
                    'items' => [[
                        'type' => 'gap',
                        'start' => 0,
                        'duration' => $startSec,
                    ]],
                ];
            } elseif ($prevEnd !== null && $startSec > $prevEnd && $blocks) {
                $blocks[count($blocks) - 1]['items'][] = [
                    'type' => 'gap',
                    'start' => $prevEnd - $blockStart,
                    'duration' => $startSec - $prevEnd,
                ];
            }
            $show = $name;
            $blockStart = $startSec;
            $blocks[] = ['show' => $name, 'items' => []];
        } elseif ($prevEnd !== null && $startSec > $prevEnd) {
            $blocks[count($blocks) - 1]['items'][] = [
                'type' => 'gap',
                'start' => $prevEnd - $blockStart,
                'duration' => $startSec - $prevEnd,
            ];
        }
        $blocks[count($blocks) - 1]['items'][] = [
            'type' => 'video',
            'id' => $entry['id'],
            'start' => $startSec - $blockStart,
            'duration' => $endSec - $startSec,
            'title' => $title,
            // Relative to channels/index.html and channels/watch.html (both
            // one level under the project root, same as ../cache/ is) --
            // not to this script's own location.
            'media_url' => "../cache/{$fileId}.mp4",
        ];
        $prevEnd = $endSec;
    }

    if ($prevEnd !== null && $prevEnd < 86400 && $blocks) {
        $blocks[count($blocks) - 1]['items'][] = [
            'type' => 'gap',
            'start' => $prevEnd - $blockStart,
            'duration' => 86400 - $prevEnd,
        ];
    }

    $schedule = ['channel' => 'USTV', 'blocks' => []];
    foreach ($blocks as $b) {
        if (!$b['items']) {
            continue;
        }
        $last = $b['items'][count($b['items']) - 1];
        $duration = (int) $last['start'] + (int) $last['duration'];
        $schedule['blocks'][] = ['duration' => $duration, 'items' => $b['items']];
    }

    JsonFile::writeAtomic(OUTPUT_PATH, $schedule);

    $itemCount = array_sum(array_map(static fn(array $b): int => count($b['items']), $schedule['blocks']));
    fwrite(STDOUT, 'Wrote ' . OUTPUT_PATH . ' (' . count($schedule['blocks']) . " blocks, {$itemCount} items)\n");
    return 0;
}

exit(main());
