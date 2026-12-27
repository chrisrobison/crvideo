<?php
// Periodic jobs. Run every minute from cron:  * * * * * php /path/server/tools/cron.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../app/bootstrap.php';

$jobs = [
    'scheduled publishes' => static fn (): int => Studio::runDuePublishes(),
    'billing reconciliation' => static fn (): int => Billing::reconcile(),
    'upload inspection' => static fn (): int => Storage::inspect(),
    'expired uploads' => static fn (): int => Storage::expire(),
    'source revalidation' => static fn (): int => Moderation::revalidate(),
    'report retention' => static fn (): int => Complaints::purge(),
    'analytics retention' => static fn (): int => Metrics::purge(),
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
exit($failed ? 1 : 0);
