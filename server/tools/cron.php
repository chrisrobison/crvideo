<?php
// Periodic jobs. Run every minute from cron:  * * * * * php /path/server/tools/cron.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

require_once __DIR__ . '/../lib/JsonFile.php';
require_once __DIR__ . '/../lib/AdminSupport.php';

$ran = JsonFile::withLock(Config::dataDir() . '/cron.lock', static function (): int {
    $jobs = [
        'scheduled publishes' => static fn (): int => Studio::runDuePublishes(),
        'billing reconciliation' => static fn (): int => Billing::reconcile(),
        'upload inspection' => static fn (): int => Storage::inspect(),
        'expired uploads' => static fn (): int => Storage::expire(),
        'source revalidation' => static fn (): int => Moderation::revalidate(),
        'report retention' => static fn (): int => Complaints::purge(),
        'analytics retention' => static fn (): int => Metrics::purge(),
        'rate limit cleanup' => static fn (): int => Db::run('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400])->rowCount(),
        'auth token cleanup' => static fn (): int => Db::run('DELETE FROM auth_tokens WHERE expires_at < ?', [time() - 86400])->rowCount(),
        'metrics minutes cleanup' => static fn (): int => Db::run('DELETE FROM metrics_minutes WHERE minute < ?', [intdiv(time() - 7200, 60)])->rowCount(),
        'tenant announcer queues' => static function (): int {
            $processed = 0;
            $worker = Config::REPO_ROOT . '/channels/announce-worker.php';
            if (!is_file($worker)) {
                return 0;
            }
            $dirs = glob(Config::dataDir() . '/orgs/*/channels/*/.announcer/jobs') ?: [];
            foreach ($dirs as $jobsDir) {
                if ($processed >= 5) {
                    break;
                }
                if (!(glob("$jobsDir/*.json") ?: [])) {
                    continue;
                }
                $channelDir = dirname($jobsDir, 2);
                $channelSlug = basename($channelDir);
                $channelsRoot = dirname($channelDir);
                $run = admin_run_subprocess([
                    admin_php_binary(),
                    $worker,
                    "--channels-root=$channelsRoot",
                    "--channel=$channelSlug",
                    '--max-jobs=3',
                ], Config::REPO_ROOT, 60);
                if ($run['exitCode'] !== 0) {
                    error_log("curtv tenant announcer ($channelSlug): " . $run['stderr']);
                }
                $processed++;
            }
            return $processed;
        },
    ];
    $failed = false;
    foreach ($jobs as $name => $job) {
        try {
            $n = $job();
            if ($n > 0) {
                fwrite(STDOUT, "$name: $n\n");
            }
        } catch (Throwable $e) {
            fwrite(STDERR, "$name failed: {$e->getMessage()}\n");
            $failed = true;
        }
    }
    Health::heartbeat($failed);
    return $failed ? 1 : 0;
}, nonBlocking: true);

exit($ran === null ? 0 : $ran);
