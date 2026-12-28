<?php
declare(strict_types=1);

/**
 * First-party, aggregate viewing counts. No account, cookie or network address
 * is stored: only a hash of a random id the browser makes for one tab session.
 * Anyone can send these events, so every figure is an estimate.
 */
final class Metrics
{
    private const EVENTS = ['tune', 'beat', 'error', 'add', 'remove'];
    private const DETAIL_DAYS = 90;

    public static function record(array $body, ?int $now = null): void
    {
        $now ??= time();
        RateLimit::hit('metrics:' . Http::ip(), 600, 600);
        $event = (string) ($body['event'] ?? '');
        $session = $body['session'] ?? '';
        $channel = self::channelKey((string) ($body['channel'] ?? ''));
        if (!in_array($event, self::EVENTS, true) || !is_string($session) || preg_match('/^[0-9a-f]{32}$/', $session) !== 1 || $channel === null) {
            throw new ApiError('Unknown event.');
        }
        $program = is_string($body['program'] ?? null) ? mb_substr(trim($body['program']), 0, 190) : '';
        $sessionHash = substr(hash('sha256', $session), 0, 32);
        $day = gmdate('Y-m-d', $now);
        if ($event !== 'beat') {
            self::add($channel, $now, $event, $program, 1);
            if ($event === 'tune') {
                Db::run('INSERT IGNORE INTO metrics_sessions (channel_key, day, session_hash) VALUES (?, ?, ?)', [$channel, $day, $sessionHash]);
            }
            return;
        }
        // One beat is one minute of playback, counted once per session per minute.
        try {
            RateLimit::hit("beat:$sessionHash:$channel:" . intdiv($now, 60), 1, 60);
        } catch (ApiError) {
            return;
        }
        self::add($channel, $now, 'minute', $program, 1);
        Db::run('INSERT INTO metrics_sessions (channel_key, day, session_hash, seconds) VALUES (?, ?, ?, 60) ON DUPLICATE KEY UPDATE seconds = seconds + 60',
            [$channel, $day, $sessionHash]);
        Db::run('INSERT INTO metrics_minutes (channel_key, minute, viewers) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE viewers = viewers + 1', [$channel, intdiv($now, 60)]);
    }

    private static function add(string $channel, int $now, string $metric, string $program, int $n): void
    {
        Db::run(
            'INSERT INTO metrics_hourly (channel_key, hour, metric, program_hash, program, value) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = value + VALUES(value)',
            [$channel, intdiv($now, 3600), $metric, $program === '' ? '' : substr(hash('sha256', $program), 0, 32), $program, $n],
        );
    }

    /** A watch key or house channel id, resolved to what counts are filed under. */
    private static function channelKey(string $id): ?string
    {
        if (preg_match('/^t-([0-9a-f]{32})$/', $id, $m) === 1) {
            return Db::one('SELECT public_id FROM channels WHERE public_id = ? OR share_token = ?', [$m[1], $m[1]])['public_id'] ?? null;
        }
        return preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/', $id) === 1 && is_file(__DIR__ . "/../../channels/$id/meta.json") ? $id : null;
    }

    public static function report(array $user, mixed $channelId, string $period): array
    {
        $channel = Channels::authorize($user, $channelId, 'channel.view');
        $level = Orgs::plan($channel['plan'])['analytics'];
        if ($level === 'none') {
            throw new ApiError('Your plan does not include analytics.', 403);
        }
        $days = ['daily' => 1, 'weekly' => 7, 'monthly' => 30][$period] ?? 7;
        $from = intdiv(time() - ($days - 1) * 86400, 86400) * 86400;
        $key = $channel['public_id'];
        $totals = array_column(Db::all(
            'SELECT metric, SUM(value) AS n FROM metrics_hourly WHERE channel_key = ? AND hour >= ? GROUP BY metric', [$key, intdiv($from, 3600)],
        ), 'n', 'metric');
        $sessions = Db::one('SELECT COUNT(*) AS n, COALESCE(AVG(NULLIF(seconds, 0)), 0) AS avg FROM metrics_sessions WHERE channel_key = ? AND day >= ?', [$key, gmdate('Y-m-d', $from)]);
        $report = [
            'period_days' => $days,
            'tune_ins' => (int) ($totals['tune'] ?? 0),
            'viewing_sessions' => (int) $sessions['n'],
            'minutes' => (int) ($totals['minute'] ?? 0),
            'playback_errors' => (int) ($totals['error'] ?? 0),
            'lineup_adds' => (int) ($totals['add'] ?? 0),
            'lineup_removes' => (int) ($totals['remove'] ?? 0),
            'daily' => array_map(static fn (array $r) => ['date' => gmdate('Y-m-d', (int) $r['d'] * 86400), 'tune_ins' => (int) $r['t'], 'minutes' => (int) $r['m']], Db::all(
                "SELECT FLOOR(hour / 24) AS d, SUM(IF(metric = 'tune', value, 0)) AS t, SUM(IF(metric = 'minute', value, 0)) AS m
                 FROM metrics_hourly WHERE channel_key = ? AND hour >= ? GROUP BY d ORDER BY d", [$key, intdiv($from, 3600)],
            )),
            'programs' => array_map(static fn (array $r) => ['title' => $r['program'], 'minutes' => (int) $r['n']], Db::all(
                "SELECT program, SUM(value) AS n FROM metrics_hourly WHERE channel_key = ? AND hour >= ? AND metric = 'minute' AND program <> ''
                 GROUP BY program_hash, program ORDER BY n DESC LIMIT 20", [$key, intdiv($from, 3600)],
            )),
            'notes' => 'Estimates from players that report. Minutes count while video plays. Returning viewers are not measured: CURTV does not identify people across visits.',
        ];
        if ($level === 'advanced') {
            $report['peak_concurrent'] = (int) Db::one('SELECT COALESCE(MAX(viewers), 0) AS n FROM metrics_minutes WHERE channel_key = ? AND minute >= ?', [$key, intdiv($from, 60)])['n'];
            $report['average_session_minutes'] = round((float) $sessions['avg'] / 60, 1);
        }
        return $report;
    }

    public static function csv(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        // A leading =, +, - or @ would be run as a formula by spreadsheets.
        $safe = static fn (mixed $v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'$v" : $v;
        $row = static fn (array $cells) => fputcsv($out, array_map($safe, $cells), ',', '"', '');
        $row(['date', 'tune_ins', 'minutes']);
        foreach ($report['daily'] as $d) {
            $row([$d['date'], $d['tune_ins'], $d['minutes']]);
        }
        $row([]);
        $row(['program', 'minutes']);
        foreach ($report['programs'] as $p) {
            $row([$p['title'], $p['minutes']]);
        }
        rewind($out);
        return (string) stream_get_contents($out);
    }

    public static function purge(): int
    {
        $before = time() - self::DETAIL_DAYS * 86400;
        return Db::run('DELETE FROM metrics_sessions WHERE day < ?', [gmdate('Y-m-d', $before)])->rowCount()
            + Db::run('DELETE FROM metrics_minutes WHERE minute < ?', [intdiv($before, 60)])->rowCount();
    }
}
