<?php
declare(strict_types=1);

/** Accounts and sessions. Responses never reveal whether an email is registered. */
final class Auth
{
    private const VERIFY_TTL = 172800; // 48 h
    private const RESET_TTL = 3600;
    private const MIN_PASSWORD = 10;

    public static function register(array $body): void
    {
        RateLimit::hit('register:' . Http::ip(), 10, 3600);
        $email = Input::email($body);
        $password = self::newPassword($body);
        $name = Input::string($body, 'display_name', 100);
        $hash = password_hash($password, PASSWORD_DEFAULT); // always hash, so timing does not reveal existing accounts
        RateLimit::hit("mail:$email", 5, 3600);
        $existing = Db::one('SELECT id, email_verified_at FROM users WHERE email = ?', [$email]);
        if ($existing !== null && $existing['email_verified_at'] !== null) {
            Mailer::send($email, 'You already have a CURTV account', "Someone tried to register with this address. To choose a new password:\n" . Mailer::link('#forgot'));
            return;
        }
        if ($existing !== null) {
            // Unverified: nobody has proven ownership yet, so the newest registration wins.
            Db::run('UPDATE users SET password_hash = ?, display_name = ?, session_version = session_version + 1 WHERE id = ?', [$hash, $name, $existing['id']]);
            $userId = (int) $existing['id'];
        } else {
            Db::run('INSERT INTO users (email, password_hash, display_name) VALUES (?, ?, ?)', [$email, $hash, $name]);
            $userId = Db::lastId();
        }
        Db::run("UPDATE auth_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = 'verify_email' AND used_at IS NULL", [$userId]);
        $token = self::issueToken($userId, 'verify_email', self::VERIFY_TTL);
        Mailer::send($email, 'Verify your CURTV email', "Open this link to finish creating your account:\n" . Mailer::link("#verify=$token"));
        Audit::log('user.register', $userId);
    }

    public static function verifyEmail(array $body): void
    {
        RateLimit::hit('token:' . Http::ip(), 20, 3600);
        // The link alone is not enough: someone else may have registered this
        // address after its owner did, with a password of their choosing.
        $token = Input::string($body, 'token', 64);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $pending = Db::one(
            "SELECT u.password_hash FROM auth_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.purpose = 'verify_email' AND t.used_at IS NULL AND t.expires_at > ?",
            [hash('sha256', $token), time()],
        );
        if ($pending !== null && !password_verify($password, $pending['password_hash'])) {
            throw new ApiError('That is not the password for this sign-up. If you did not choose it, use "Forgot your password?".');
        }
        $userId = self::consumeToken($token, 'verify_email');
        Db::run('UPDATE users SET email_verified_at = NOW() WHERE id = ?', [$userId]);
        Audit::log('user.verify', $userId);
    }

    public static function login(array $body): array
    {
        $email = Input::email($body);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $ip = Http::ip();
        RateLimit::hit("login-ip:$ip", 40, 900);
        RateLimit::hit("login:$ip:$email", 10, 900);
        $user = Db::one('SELECT * FROM users WHERE email = ?', [$email]);
        // A real hash of a random value, so an unknown email costs the same as a wrong password.
        static $dummy = null;
        $dummy ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        $ok = password_verify($password, $user['password_hash'] ?? $dummy);
        if (!$ok || $user === null || $user['email_verified_at'] === null || $user['disabled_at'] !== null) {
            throw new ApiError('Wrong email or password, or the email is not verified yet.', 401);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true); // defeats session fixation
        }
        $_SESSION = ['user_id' => (int) $user['id'], 'session_version' => (int) $user['session_version']];
        Audit::log('user.login', (int) $user['id']);
        return self::publicUser($user);
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            session_destroy();
            if (!headers_sent()) {
                setcookie(session_name(), '', [
                    'expires' => time() - 3600,
                    'path' => $params['path'] ?: '/',
                    'domain' => $params['domain'] ?? '',
                    'secure' => (bool) ($params['secure'] ?? false),
                    'httponly' => (bool) ($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]);
            }
        }
    }

    /** The signed-in user row, or null. Re-checked against the database on every request. */
    public static function user(): ?array
    {
        $id = $_SESSION['user_id'] ?? null;
        if (!is_int($id)) {
            return null;
        }
        $user = Db::one('SELECT * FROM users WHERE id = ?', [$id]);
        if ($user === null || $user['disabled_at'] !== null || (int) $user['session_version'] !== ($_SESSION['session_version'] ?? null)) {
            $_SESSION = [];
            return null;
        }
        return $user;
    }

    public static function requireUser(): array
    {
        return self::user() ?? throw new ApiError('Sign in first.', 401);
    }

    public static function publicUser(array $user): array
    {
        return ['email' => $user['email'], 'display_name' => $user['display_name'], 'platform_role' => $user['platform_role']];
    }

    public static function requestReset(array $body): void
    {
        RateLimit::hit('reset-ip:' . Http::ip(), 10, 3600);
        $email = Input::email($body);
        RateLimit::hit("mail:$email", 5, 3600);
        $user = Db::one('SELECT id FROM users WHERE email = ? AND disabled_at IS NULL', [$email]);
        if ($user !== null) {
            $token = self::issueToken((int) $user['id'], 'reset_password', self::RESET_TTL);
            Mailer::send($email, 'Reset your CURTV password', "Open this link within one hour:\n" . Mailer::link("#reset=$token"));
        }
    }

    /** Also verifies the email (the link proves control of it) and ends every session. */
    public static function resetPassword(array $body): void
    {
        RateLimit::hit('token:' . Http::ip(), 20, 3600);
        $password = self::newPassword($body);
        $userId = self::consumeToken(Input::string($body, 'token', 64), 'reset_password');
        Db::run(
            'UPDATE users SET password_hash = ?, session_version = session_version + 1, email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?',
            [password_hash($password, PASSWORD_DEFAULT), $userId],
        );
        Db::run("UPDATE auth_tokens SET used_at = NOW() WHERE user_id = ? AND purpose = 'reset_password' AND used_at IS NULL", [$userId]);
        Audit::log('user.password_reset', $userId);
    }

    public static function newPassword(array $body): string
    {
        $password = $body['password'] ?? null;
        // 72 bytes is bcrypt's limit; longer input would be silently truncated.
        if (!is_string($password) || mb_strlen($password) < self::MIN_PASSWORD || strlen($password) > 72) {
            throw new ApiError('Passwords must be ' . self::MIN_PASSWORD . ' to 72 characters.');
        }
        return $password;
    }

    private static function issueToken(int $userId, string $purpose, int $ttl): string
    {
        $token = bin2hex(random_bytes(32));
        Db::run(
            'INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at) VALUES (?, ?, ?, ?)',
            [$userId, $purpose, hash('sha256', $token), time() + $ttl],
        );
        return $token;
    }

    /** Single use: the UPDATE claims the token atomically. */
    private static function consumeToken(string $token, string $purpose): int
    {
        $hash = hash('sha256', $token);
        $claimed = Db::run(
            'UPDATE auth_tokens SET used_at = NOW() WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > ?',
            [$hash, $purpose, time()],
        )->rowCount();
        if ($claimed !== 1) {
            throw new ApiError('That link is invalid or has expired.');
        }
        return (int) Db::one('SELECT user_id FROM auth_tokens WHERE token_hash = ?', [$hash])['user_id'];
    }
}
