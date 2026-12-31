<?php
declare(strict_types=1);

// server/lib/AdminSupport.php
//
// Shared bootstrap every admin-UI PHP endpoint (series-admin.php,
// channel-admin.php, and any future one) requires first. Three jobs:
//
//  1. ACCESS CONTROL -- admin_require_auth(): a signed-in platform
//     administrator, plus a CSRF token on writes. These endpoints edit the
//     operator's own channels/ and series/; tenants use api/studio.php
//     instead (see docs/accounts.md). Without a configured database every
//     request is refused.
//
//  2. PATH/ID SAFETY -- separate from (1): whoever is signed in,
//     nothing here ever lets a request body steer a filesystem path or a
//     subprocess argument unchecked. Every id that becomes part of a
//     path (a series id, a channel id) is validated against a strict
//     whitelist regex AND, where it's expected to already exist, against
//     the real filesystem -- never trusted from a request body as a bare
//     string.
//
//  3. Small shared utilities: JSON request/response helpers, an atomic
//     JSON file writer (temp file + rename + one-generation .bak -- the
//     same pattern as youtube-import/src/YouTubeSeriesWriter.php and
//     channels/publish/src/ScheduleWriter.php -- series.json writes in
//     series-admin.php reuse YouTubeSeriesWriter directly instead of
//     this helper, since it already is exactly the right class;
//     catalog.json/programming.json writes in channel-admin.php use this
//     helper, mirrored rather than shared, since ScheduleWriter's
//     equivalent isn't exposed as a public reusable method), and a safe
//     subprocess runner.

const ADMIN_ROOT = __DIR__ . '/../..'; // repo root (server/lib/../..)
const ADMIN_SERIES_DIR = ADMIN_ROOT . '/series';
const ADMIN_CHANNELS_DIR = ADMIN_ROOT . '/channels';
const ADMIN_ID_PATTERN = '/^[a-z0-9][a-z0-9-]*$/'; // same convention as CHANNEL_ID (broadcast.js) and series ids everywhere else

/** True only when $file is the script the web server was asked to run, so
 *  other code can require an endpoint for its functions without triggering it. */
function admin_is_entry_script(string $file): bool
{
    return PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath($file);
}

/**
 * Authenticates the request and returns the tree it works on (see
 * server/app/Context.php). Fails closed: any problem refuses the request.
 *
 * @param array<string,string> $orgPermissions action => permission for ?org= requests
 * @return array{org:?array,user:?array,channels:string,series:string,bumps:string}
 */
function admin_require_auth(array $orgPermissions = []): array
{
    try {
        foreach (['Config', 'Db', 'Http', 'Support', 'Auth', 'Orgs', 'Context'] as $class) {
            require_once __DIR__ . "/../app/$class.php";
        }
        Http::startSession();
        $context = StudioContext::enter($orgPermissions);
        session_write_close(); // publishes and imports run long; do not hold the session lock
        return $context;
    } catch (ApiError $e) {
        admin_json_response($e->status, ['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('curtv admin auth: ' . $e->getMessage());
        admin_json_response(503, ['ok' => false, 'error' => 'Accounts are not configured; see docs/accounts.md.']);
    }
}

/** Unexpected errors are logged, never echoed (messages can contain paths). */
function admin_internal_error(Throwable $e): never
{
    error_log('curtv admin: ' . $e);
    if (class_exists('ApiError', false) && $e instanceof ApiError) {
        admin_json_response($e->status, ['ok' => false, 'error' => $e->getMessage()]);
    }
    admin_json_response(500, ['ok' => false, 'error' => 'Internal error.']);
}

function admin_json_response(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** @return array<string,mixed> empty array if the body is missing/not a JSON object */
function admin_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode((string) $raw, true);
    return is_array($data) ? $data : [];
}

function admin_valid_id(mixed $id): bool
{
    return is_string($id) && $id !== '' && strlen($id) <= 100 && preg_match(ADMIN_ID_PATTERN, $id) === 1;
}

/** Validates $id's shape AND that series/<id>/series.json really exists
 *  on disk right now. Returns the absolute path on success, null on any
 *  failure -- callers must treat null as "reject the request". */
function admin_existing_series_path(mixed $id, string $seriesDir = ADMIN_SERIES_DIR): ?string
{
    if (!admin_valid_id($id)) {
        return null;
    }
    $path = "$seriesDir/$id/series.json";
    return is_file($path) ? $path : null;
}

/** Validates $id's shape and that it does NOT already exist -- for
 *  creating a brand-new series via import, so a request can never
 *  silently overwrite an existing one through this path. */
function admin_new_series_path(mixed $id, string $seriesDir = ADMIN_SERIES_DIR): ?string
{
    if (!admin_valid_id($id)) {
        return null;
    }
    $dir = "$seriesDir/$id";
    return is_dir($dir) ? null : "$dir/series.json";
}

function admin_existing_channel_dir(mixed $id, string $channelsDir = ADMIN_CHANNELS_DIR): ?string
{
    if (!admin_valid_id($id)) {
        return null;
    }
    $dir = "$channelsDir/$id";
    return (is_dir($dir) && is_file("$dir/meta.json")) ? $dir : null;
}

/** @return array<string,string> series id => absolute series.json path, for every series directory on disk */
function admin_list_series_paths(string $seriesDir = ADMIN_SERIES_DIR): array
{
    $out = [];
    foreach (glob($seriesDir . '/*/series.json') ?: [] as $path) {
        $id = basename(dirname($path));
        if (admin_valid_id($id)) {
            $out[$id] = $path;
        }
    }
    ksort($out);
    return $out;
}

/** @return array<string,string> channel id => absolute channel directory, for every channel directory on disk */
function admin_list_channel_dirs(string $channelsDir = ADMIN_CHANNELS_DIR): array
{
    $out = [];
    foreach (glob($channelsDir . '/*/meta.json') ?: [] as $path) {
        $id = basename(dirname($path));
        if (admin_valid_id($id)) {
            $out[$id] = dirname($path);
        }
    }
    ksort($out);
    return $out;
}

/** Atomic write (temp file + rename) with a single-generation .bak --
 *  mirrors youtube-import/src/YouTubeSeriesWriter.php and
 *  channels/publish/src/ScheduleWriter.php. */
function admin_atomic_write_json(string $path, array $data): void
{
    require_once __DIR__ . '/JsonFile.php';
    JsonFile::writeAtomic(
        $path,
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        0775,
        true,
        0664,
    );
}

/** Runs $fn while holding an exclusive flock on $lockPath. */
function admin_with_lock(string $lockPath, callable $fn, bool $nonBlocking = false): mixed
{
    require_once __DIR__ . '/JsonFile.php';
    return JsonFile::withLock($lockPath, $fn, $nonBlocking);
}

/** The CLI PHP binary to shell out to. PHP_BINARY is unreliable under
 *  some web server SAPIs (e.g. may point at php-fpm's own binary, not a
 *  usable CLI executable, or be empty under mod_php) -- prefer an
 *  explicit CRVIDEO_PHP_BINARY env var when set, fall back to PHP_BINARY
 *  only if it looks like a real, executable CLI binary, else fall back
 *  to bare "php" relying on $PATH. */
function admin_php_binary(): string
{
    $override = getenv('CRVIDEO_PHP_BINARY');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    if (PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
        return PHP_BINARY;
    }
    return 'php';
}

/**
 * Runs a subprocess from an argv ARRAY -- never a shell string. PHP
 * passes each element as a literal argument with no shell interpretation
 * at all (this is not "escaping", the shell is never invoked), which is
 * the strongest available protection against command injection
 * regardless of what the arguments contain. This is still not a
 * substitute for the path/id whitelisting above: an argument that's
 * perfectly safe from a shell's point of view can still be a path-
 * traversal string from this application's point of view, which is why
 * every argument that becomes a filesystem path is whitelist-validated
 * *before* it ever reaches this function, not relied on this function to
 * catch.
 *
 * Uses non-blocking pipes + stream_select() so large stderr/stdout output
 * can never deadlock on the OS pipe buffer, and enforces $timeoutSeconds.
 *
 * @param list<string> $argv
 * @return array{exitCode:int, stdout:string, stderr:string, timedOut?:bool}
 */
function admin_run_subprocess(array $argv, ?string $cwd = null, int $timeoutSeconds = 120): array
{
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($argv, $descriptors, $pipes, $cwd ?? ADMIN_ROOT);
    if (!is_resource($process)) {
        throw new RuntimeException('Failed to start subprocess: ' . ($argv[0] ?? ''));
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $open = [1 => $pipes[1], 2 => $pipes[2]];
    $deadline = microtime(true) + max(1, $timeoutSeconds);
    $timedOut = false;

    while ($open !== []) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            $timedOut = true;
            break;
        }
        $read = array_values($open);
        $write = null;
        $except = null;
        $sec = (int) floor($remaining);
        $usec = (int) (($remaining - $sec) * 1_000_000);
        $ready = @stream_select($read, $write, $except, $sec, $usec);
        if ($ready === false) {
            continue;
        }
        foreach ($open as $fd => $stream) {
            $chunk = fread($stream, 65536);
            if ($chunk !== false && $chunk !== '') {
                if ($fd === 1) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
            if (feof($stream)) {
                fclose($stream);
                unset($open[$fd]);
            }
        }
    }

    if ($timedOut) {
        @proc_terminate($process);
        $grace = microtime(true) + 0.5;
        while (microtime(true) < $grace) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(20000);
        }
        $status = proc_get_status($process);
        if ($status['running']) {
            @proc_terminate($process, 9);
        }
        foreach ($open as $stream) {
            $tail = @stream_get_contents($stream);
            if ($tail !== false && $tail !== '') {
                if ($stream === $pipes[1]) {
                    $stdout .= $tail;
                } else {
                    $stderr .= $tail;
                }
            }
            fclose($stream);
        }
        proc_close($process);
        return [
            'exitCode' => 124,
            'stdout' => $stdout,
            'stderr' => $stderr . ($stderr !== '' && !str_ends_with($stderr, "\n") ? "\n" : '') . "Timed out after {$timeoutSeconds}s.",
            'timedOut' => true,
        ];
    }

    $exitCode = proc_close($process);
    return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
}
