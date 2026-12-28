<?php
declare(strict_types=1);

/**
 * Which channels/series/bumps tree an admin endpoint works on.
 *
 * No ?org= : the operator's own repo tree, platform administrators only.
 * ?org=<id>: that organization's workspace, for members whose role grants the
 *            permission the action needs. Unknown actions are refused.
 */
final class StudioContext
{
    private static ?array $current = null;

    public static function operator(): array
    {
        $root = Config::REPO_ROOT;
        return ['org' => null, 'user' => null, 'channels' => "$root/channels", 'series' => "$root/series", 'bumps' => "$root/bumps"];
    }

    public static function forOrg(array $org, ?array $user): array
    {
        $ws = Orgs::workspace($org['public_id']);
        foreach (['channels', 'series', 'bumps'] as $dir) {
            if (!is_dir("$ws/$dir")) {
                @mkdir("$ws/$dir", 0770, true);
            }
        }
        return ['org' => $org, 'user' => $user, 'channels' => "$ws/channels", 'series' => "$ws/series", 'bumps' => "$ws/bumps"];
    }

    /** @param array<string,string> $permissions action => permission, for tenant requests */
    public static function enter(array $permissions): array
    {
        $user = Auth::user();
        if ($user === null) {
            throw new ApiError('Sign in first.', 401);
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method !== 'GET') {
            Http::requireCsrf();
        }
        $orgId = $_GET['org'] ?? null;
        if ($orgId === null) {
            if ($user['platform_role'] !== 'admin') {
                throw new ApiError('Platform administrators only.', 403);
            }
            return self::$current = ['user' => $user] + self::operator();
        }
        $action = $method === 'GET' ? ($_GET['action'] ?? '') : (Http::body()['action'] ?? '');
        if (!is_string($action) || !isset($permissions[$action])) {
            throw new ApiError('That is not available to broadcasters.', 403);
        }
        $org = Orgs::authorize($user, $orgId, $permissions[$action]);
        if ($method !== 'GET') {
            RateLimit::hit('studio-write:' . $org['id'], 900, 3600);
        }
        return self::$current = self::forOrg($org, $user);
    }

    public static function current(): array
    {
        return self::$current ?? self::operator();
    }

    /** Removes server paths from publisher/importer output shown to tenants. */
    public static function scrub(array $result): array
    {
        if ((self::$current['org'] ?? null) === null) {
            return $result;
        }
        $from = [Orgs::workspace(self::$current['org']['public_id']) . '/', (string) realpath(Config::REPO_ROOT) . '/', Config::REPO_ROOT . '/'];
        foreach (['stdout', 'stderr'] as $key) {
            if (isset($result[$key])) {
                $result[$key] = str_replace($from, '', (string) $result[$key]);
            }
        }
        return $result;
    }
}
