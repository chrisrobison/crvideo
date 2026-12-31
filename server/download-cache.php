#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

umask(0002); // new files 664 / dirs 775 (dirs are setgid www-data): the web server and the CLI user both write these trees

// server/download-cache.php
//
// Pre-fetches the Drive-hosted video file for the playlist entry that is
// currently airing, plus the one airing next, down to local disk -- so
// sync-player.html can play a same-origin static file instead of every
// viewer's browser streaming straight from the Drive API with an OAuth
// token in the URL. That direct-from-browser pattern is what was tripping
// Google's anti-abuse "automated queries" block; a local copy sidesteps it
// entirely (no cross-site request, no token in the URL, no ORB involved).
//
// Run this on a short interval via cron (see server/README.md) -- it's
// cheap to invoke repeatedly since it only downloads what's missing and
// exits immediately once the two wanted files are present.
//
// Dependencies: PHP's curl + openssl + json extensions (all bundled with a
// normal PHP install, nothing to composer-install).
//
// One-time setup required before this will work: server/README.md.

require_once __DIR__ . '/lib/JsonFile.php';

const ROOT = __DIR__ . '/..';
const PLAYLIST_PATH = ROOT . '/playlist.json';
const CACHE_DIR = ROOT . '/cache';
const MANIFEST_PATH = CACHE_DIR . '/manifest.json';
const KEY_PATH = __DIR__ . '/service-account.json';

const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.readonly';
const TOKEN_URL = 'https://oauth2.googleapis.com/token';
const FFMPEG_BIN = '/usr/bin/ffmpeg';
const DRIVE_FILE_ID_PATTERN = '/^[A-Za-z0-9_-]{10,128}$/';

function log_line(string $msg): void
{
    fwrite(STDOUT, gmdate('c') . ' ' . $msg . PHP_EOL);
}

function base64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** Mint a short-lived Drive-readonly access token from the service-account key. */
function getAccessToken(): string
{
    if (!is_file(KEY_PATH)) {
        throw new RuntimeException(
            'Missing server/service-account.json -- see server/README.md for the one-time ' .
            'service-account setup (create it, share the Drive folder with it, drop the JSON key here).'
        );
    }
    $key = json_decode((string) file_get_contents(KEY_PATH), true);
    if (!is_array($key) || empty($key['private_key']) || empty($key['client_email'])) {
        throw new RuntimeException('service-account.json is missing private_key/client_email.');
    }

    $now = time();
    $header = base64url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = base64url((string) json_encode([
        'iss' => $key['client_email'],
        'scope' => DRIVE_SCOPE,
        'aud' => TOKEN_URL,
        'iat' => $now,
        'exp' => $now + 3600,
    ]));
    $signingInput = $header . '.' . $claims;

    $signature = '';
    if (!openssl_sign($signingInput, $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Failed to sign JWT with the service-account private key.');
    }
    $jwt = $signingInput . '.' . base64url($signature);

    $ch = curl_init(TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException("Token request failed: $err");
    }
    $data = json_decode((string) $body, true);
    if ($status !== 200 || empty($data['access_token'])) {
        throw new RuntimeException("Token request returned HTTP $status: $body");
    }
    return $data['access_token'];
}

/** seconds-since-local-midnight in $tz -- mirrors sync-player.html's math. */
function secondsSinceMidnight(DateTimeImmutable $now, string $tz): int
{
    $local = $now->setTimezone(new DateTimeZone($tz));
    return ((int) $local->format('H')) * 3600 + ((int) $local->format('i')) * 60 + ((int) $local->format('s'));
}

function loadPlaylist(): array
{
    $raw = json_decode((string) file_get_contents(PLAYLIST_PATH), true);
    if (!is_array($raw) || empty($raw['recurring'])) {
        throw new RuntimeException('download-cache.php only supports the recurring playlist format right now.');
    }
    $entries = $raw['entries'];
    usort($entries, fn(array $a, array $b) => $a['startSec'] <=> $b['startSec']);
    return ['entries' => $entries, 'timezone' => $raw['timezone'] ?? 'UTC'];
}

function findCurrentAndNext(array $entries, int $nowSec): array
{
    if (!$entries) {
        return ['current' => null, 'next' => null];
    }
    $idx = null;
    foreach ($entries as $i => $e) {
        if ($nowSec >= $e['startSec'] && $nowSec < $e['endSec']) {
            $idx = $i;
            break;
        }
    }
    if ($idx === null) {
        // Inside a gap: pick the next upcoming entry after $nowSec, wrapping to
        // $entries[0] only when $nowSec is past the last entry of the cycle.
        foreach ($entries as $e) {
            if ($e['startSec'] > $nowSec) {
                return ['current' => null, 'next' => $e];
            }
        }
        return ['current' => null, 'next' => $entries[0]];
    }
    return ['current' => $entries[$idx], 'next' => $entries[($idx + 1) % count($entries)]];
}

function downloadToFile(string $fileId, string $token, string $destPath): void
{
    if (preg_match(DRIVE_FILE_ID_PATTERN, $fileId) !== 1) {
        throw new InvalidArgumentException('Invalid driveFileId.');
    }
    $tmpPath = $destPath . '.part';
    $fh = fopen($tmpPath, 'wb');
    if ($fh === false) {
        throw new RuntimeException("Could not open $tmpPath for writing.");
    }

    $ch = curl_init("https://www.googleapis.com/drive/v3/files/" . rawurlencode($fileId) . "?alt=media");
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ["Authorization: Bearer $token"],
        CURLOPT_FILE => $fh,
        CURLOPT_TIMEOUT => 1800, // large files; generous ceiling
        CURLOPT_CONNECTTIMEOUT => 30,
    ]);
    $ok = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    fclose($fh);

    if (!$ok || $status !== 200) {
        @unlink($tmpPath);
        throw new RuntimeException("Download failed (HTTP $status): $err");
    }
    rename($tmpPath, $destPath);
}

/** Stream-copy remux: fragmented MP4 (moov + thousands of moof/mdat pairs,
 *  mvhd duration 0) -> standard single-moov "faststart" MP4 with a real
 *  declared duration and full sample tables. The Drive exports are
 *  fragmented (iso5/iso6 brand) -- fine for ffprobe/ffmpeg, which scan every
 *  fragment's tfdt/trun to work out timing, but a browser's lightweight
 *  <video src> engine does not do that: it reads mvhd's duration directly,
 *  sees 0, and can never resolve `duration` or compute a byte offset for an
 *  arbitrary seek -- readyState sits at HAVE_NOTHING forever. No re-encode,
 *  just a container rewrite (~15s for a 1.2GB file on this box). */
function remux(string $rawPath, string $destPath): void
{
    $tmpPath = $destPath . '.part';
    $cmd = sprintf(
        '%s -v error -i %s -c copy -movflags +faststart -f mp4 -y %s 2>&1',
        escapeshellcmd(FFMPEG_BIN),
        escapeshellarg($rawPath),
        escapeshellarg($tmpPath)
    );
    exec($cmd, $output, $exitCode);
    if ($exitCode !== 0 || !is_file($tmpPath) || filesize($tmpPath) === 0) {
        @unlink($tmpPath);
        throw new RuntimeException('ffmpeg remux failed (exit ' . $exitCode . '): ' . implode(' | ', $output));
    }
    rename($tmpPath, $destPath);
}

function readManifest(): array
{
    return JsonFile::read(MANIFEST_PATH) ?? [];
}

function cleanupOrphanedPartFiles(): void
{
    // Guarded by an exclusive non-blocking flock on CACHE_DIR/.lock in main()
    // (in addition to any cron `flock -n`), so only one instance ever runs at a
    // time -- any .part/.raw file found here is leftover from a crashed run.
    $patterns = ['/*.mp4.part', '/*.mp4.raw', '/*.mp4.raw.part'];
    foreach ($patterns as $pattern) {
        foreach (glob(CACHE_DIR . $pattern) ?: [] as $f) {
            log_line('Removing orphaned temp file ' . basename($f));
            @unlink($f);
        }
    }
}

function main(): int
{
    if (!is_dir(CACHE_DIR) && !mkdir(CACHE_DIR, 0775, true) && !is_dir(CACHE_DIR)) {
        log_line('Could not create cache directory: ' . CACHE_DIR);
        return 1;
    }

    $exit = JsonFile::withLock(CACHE_DIR . '/.lock', static function (): int {
        cleanupOrphanedPartFiles();

        ['entries' => $entries, 'timezone' => $tz] = loadPlaylist();
        $nowSec = secondsSinceMidnight(new DateTimeImmutable('now'), $tz);
        ['current' => $current, 'next' => $next] = findCurrentAndNext($entries, $nowSec);
        $wanted = array_values(array_filter([$current, $next], static function (?array $e): bool {
            return is_array($e) && is_string($e['driveFileId'] ?? null) && $e['driveFileId'] !== '';
        }));

        if (!$wanted) {
            log_line('Nothing Drive-backed scheduled right now; nothing to do.');
            return 0;
        }

        $manifest = readManifest();
        $keepIds = [];
        $token = null;
        $hadFailure = false;

        foreach ($wanted as $entry) {
            $fileId = (string) $entry['driveFileId'];
            $title = (string) ($entry['title'] ?? $fileId);
            if (preg_match(DRIVE_FILE_ID_PATTERN, $fileId) !== 1) {
                log_line("Skipping \"$title\": invalid driveFileId.");
                $hadFailure = true;
                continue;
            }
            $keepIds[] = $fileId;
            $destPath = CACHE_DIR . "/$fileId.mp4";

            if (is_file($destPath) && filesize($destPath) > 0) {
                $manifest[$fileId] = [
                    'ready' => true,
                    'path' => "cache/$fileId.mp4",
                    'title' => $title,
                    'updatedAt' => $manifest[$fileId]['updatedAt'] ?? gmdate('c'),
                ];
                continue;
            }

            log_line("Downloading \"$title\" ($fileId)...");
            $rawPath = CACHE_DIR . "/$fileId.mp4.raw";
            try {
                $token ??= getAccessToken();
                downloadToFile($fileId, $token, $rawPath);
                log_line("Remuxing \"$title\" for seekable playback...");
                remux($rawPath, $destPath);
                @unlink($rawPath);
                $manifest[$fileId] = [
                    'ready' => true,
                    'path' => "cache/$fileId.mp4",
                    'title' => $title,
                    'updatedAt' => gmdate('c'),
                ];
                log_line("Done: \"$title\"");
            } catch (Throwable $e) {
                @unlink($rawPath);
                log_line("FAILED to download \"$title\" ($fileId): " . $e->getMessage());
                $manifest[$fileId] = [
                    'ready' => false,
                    'title' => $title,
                    'error' => $e->getMessage(),
                    'updatedAt' => gmdate('c'),
                ];
                $hadFailure = true;
            }
        }

        // Keep the cache to exactly what's current/next -- evict everything else
        // (manifest entries and the .mp4 files themselves) so disk usage stays
        // bounded to ~2 segments instead of growing toward the full 24h loop.
        foreach (array_keys($manifest) as $id) {
            if (!in_array($id, $keepIds, true)) {
                unset($manifest[$id]);
            }
        }
        foreach (glob(CACHE_DIR . '/*.mp4') ?: [] as $f) {
            $id = basename($f, '.mp4');
            if (!in_array($id, $keepIds, true)) {
                log_line('Evicting stale cached file ' . basename($f));
                @unlink($f);
            }
        }

        JsonFile::writeAtomic(MANIFEST_PATH, $manifest);
        return $hadFailure ? 1 : 0;
    }, nonBlocking: true);

    if ($exit === null) {
        log_line('Another download-cache.php run is already in progress; exiting.');
        return 0;
    }
    return (int) $exit;
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    exit(main());
}
