<?php
declare(strict_types=1);

/** Small cross-cutting helpers: input checks, rate limits, audit, mail. */
final class Input
{
    public static function string(array $body, string $key, int $max = 200, bool $required = true): string
    {
        $value = $body[$key] ?? '';
        if (!is_string($value) || mb_strlen($value = trim($value)) > $max || preg_match('/[\x00-\x08\x0b-\x1f]/', $value)) {
            throw new ApiError("Invalid $key.");
        }
        if ($required && $value === '') {
            throw new ApiError("$key is required.");
        }
        return $value;
    }

    public static function email(array $body, string $key = 'email'): string
    {
        $email = strtolower(self::string($body, $key, 254));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiError('Enter a valid email address.');
        }
        return $email;
    }

    /** An absolute http(s) URL without credentials. Never fetched server-side. */
    public static function httpUrl(string $url): string
    {
        $parts = parse_url($url);
        if (strlen($url) > 1000 || preg_match('/[\s\x00-\x1f"<>]/', $url) || !is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new ApiError('Enter a full http:// or https:// URL.');
        }
        return $url;
    }
}

final class RateLimit
{
    /** Fixed window counter; throws 429 once $max is exceeded. */
    public static function hit(string $bucket, int $max, int $windowSeconds): void
    {
        $key = hash('sha256', $bucket);
        $now = time();
        $cutoff = $now - $windowSeconds;
        Db::run(
            'INSERT INTO rate_limits (bucket_key, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = IF(window_start <= ?, 1, hits + 1), window_start = IF(window_start <= ?, ?, window_start)',
            [$key, $now, $cutoff, $cutoff, $now],
        );
        if ((int) Db::one('SELECT hits FROM rate_limits WHERE bucket_key = ?', [$key])['hits'] > $max) {
            throw new ApiError('Too many attempts. Wait a while and try again.', 429);
        }
    }
}

/** Monthly plan allowances for costly work (speech synthesis, AI writing). */
final class Usage
{
    public static function used(int $orgId, string $metric): int
    {
        return (int) (Db::one('SELECT used FROM usage_counters WHERE org_id = ? AND metric = ? AND period = ?', [$orgId, $metric, gmdate('Y-m')])['used'] ?? 0);
    }

    /** Atomic: concurrent calls cannot exceed the allowance. */
    public static function consume(array $org, string $metric, int $n): void
    {
        $limit = Orgs::limits($org)[$metric . '_per_month'] ?? 0;
        $period = gmdate('Y-m');
        Db::run('INSERT IGNORE INTO usage_counters (org_id, metric, period, used) VALUES (?, ?, ?, 0)', [$org['id'], $metric, $period]);
        $ok = Db::run(
            'UPDATE usage_counters SET used = used + ? WHERE org_id = ? AND metric = ? AND period = ? AND used + ? <= ?',
            [$n, $org['id'], $metric, $period, $n, $limit],
        )->rowCount() === 1;
        if (!$ok) {
            throw new ApiError("Your plan's monthly $metric allowance is used up.", 403);
        }
    }
}

final class Audit
{
    public static function log(string $action, ?int $actorId, ?int $orgId = null, string $target = ''): void
    {
        Db::run(
            'INSERT INTO audit_log (actor_user_id, org_id, action, target, ip) VALUES (?, ?, ?, ?, ?)',
            [$actorId, $orgId, $action, mb_substr($target, 0, 190), Http::ip()],
        );
    }
}

final class Mailer
{
    /** CRVIDEO_MAIL_DRIVER=mail uses PHP mail(); the default "log" driver writes
     *  to $CRVIDEO_DATA_DIR/mail/ (development; contains live links). */
    public static function send(string $to, string $subject, string $text): void
    {
        if (Config::get('CRVIDEO_MAIL_DRIVER', 'log') === 'mail') {
            $from = Config::require('CRVIDEO_MAIL_FROM');
            if (!mail($to, $subject, $text, ['From' => $from, 'Content-Type' => 'text/plain; charset=utf-8'])) {
                error_log('curtv: mail() failed');
            }
            return;
        }
        $dir = Config::dataDir() . '/mail';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents("$dir/outbox.log", json_encode(['to' => $to, 'subject' => $subject, 'text' => $text]) . "\n", FILE_APPEND | LOCK_EX);
    }

    public static function link(string $fragment): string
    {
        return rtrim(Config::require('CRVIDEO_BASE_URL'), '/') . '/account/' . $fragment;
    }
}
