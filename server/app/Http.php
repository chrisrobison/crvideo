<?php
declare(strict_types=1);

/** An error whose message is safe to show the caller. */
final class ApiError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}

final class Http
{
    public static function json(int $status, array $body): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        if (!headers_sent() && !self::hasHeader('Cache-Control')) {
            header('Cache-Control: no-store');
        }
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    private static function hasHeader(string $name): bool
    {
        foreach (headers_list() as $header) {
            if (stripos($header, "$name:") === 0) {
                return true;
            }
        }
        return false;
    }

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('curtv_session');
        session_set_cookie_params([
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => str_starts_with((string) Config::get('CRVIDEO_BASE_URL', ''), 'https://'),
        ]);
        session_start();
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public static function requireCsrf(): void
    {
        $given = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($given === '' || !hash_equals(self::csrfToken(), $given)) {
            throw new ApiError('Your session token is missing or stale. Reload the page.', 403);
        }
    }

    public static function body(int $max = 262144): array
    {
        $raw = file_get_contents('php://input', false, null, 0, $max + 1);
        if (strlen((string) $raw) > $max) {
            throw new ApiError('Request too large.', 413);
        }
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : [];
    }

    public static function ip(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli');
        $trustedRaw = (string) Config::get('CRVIDEO_TRUSTED_PROXIES', '');
        if ($trustedRaw === '' || !isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return $remote;
        }
        $trusted = array_values(array_filter(array_map('trim', explode(',', $trustedRaw))));
        if (!in_array($remote, $trusted, true)) {
            return $remote;
        }
        $chain = array_reverse(array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])));
        foreach ($chain as $candidate) {
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false && !in_array($candidate, $trusted, true)) {
                return $candidate;
            }
        }
        return $remote;
    }

    /** Shared dispatcher for api/*.php: session, CSRF on writes, safe errors. */
    public static function api(callable $get, callable $post, int $maxBody = 262144): never
    {
        try {
            self::startSession();
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            if ($method === 'GET') {
                self::json(200, ['ok' => true] + $get((string) ($_GET['action'] ?? '')));
            }
            if ($method === 'POST') {
                self::requireCsrf();
                $body = self::body($maxBody);
                self::json(200, ['ok' => true] + $post((string) ($body['action'] ?? ''), $body));
            }
            throw new ApiError('GET or POST only.', 405);
        } catch (ApiError $e) {
            self::json($e->status, ['ok' => false, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            error_log('curtv api: ' . $e);
            self::json(500, ['ok' => false, 'error' => 'Internal error.']);
        }
    }
}
