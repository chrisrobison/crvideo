<?php
declare(strict_types=1);

/** Operational checks for the admin console and monitoring. */
final class Health
{
    public static function heartbeat(bool $failed): void
    {
        @file_put_contents(Config::dataDir() . '/cron-last-run.json', json_encode(['at' => time(), 'failed' => $failed]));
    }

    public static function check(): array
    {
        $dir = Config::dataDir();
        $cron = json_decode((string) @file_get_contents("$dir/cron-last-run.json"), true) ?: [];
        $count = static fn (string $sql, array $args = []): int => (int) Db::one($sql, $args)['n'];
        $checks = [
            'data_directory_writable' => is_writable($dir),
            'disk_free_gb' => round((float) @disk_free_space($dir) / 1e9, 1),
            'cron_ran_recently' => ($cron['at'] ?? 0) > time() - 300,
            'cron_last_failed' => (bool) ($cron['failed'] ?? false),
            'ffprobe_available' => trim((string) @shell_exec('command -v ffprobe')) !== '',
            'square_configured' => SquareClient::configured(),
            'storage_configured' => S3::configured(),
            'reviews_waiting' => $count("SELECT COUNT(*) AS n FROM channels WHERE visibility = 'public' AND review_state IN ('submitted','under_review')"),
            'reports_open' => $count("SELECT COUNT(*) AS n FROM complaints WHERE status IN ('received','reviewing','counter_notice')"),
            'failed_scheduled_publishes' => $count('SELECT COUNT(*) AS n FROM scheduled_publishes WHERE error IS NOT NULL'),
            'playback_errors_24h' => $count("SELECT COALESCE(SUM(value), 0) AS n FROM metrics_hourly WHERE metric = 'error' AND hour >= ?", [intdiv(time(), 3600) - 24]),
        ];
        return ['ok' => $checks['data_directory_writable'] && $checks['cron_ran_recently'] && !$checks['cron_last_failed'], 'checks' => $checks];
    }
}
