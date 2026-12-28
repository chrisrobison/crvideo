<?php
declare(strict_types=1);

/** Deployment configuration: environment variables win, then the untracked
 *  server/config.local.php (returns an array keyed by the same names). */
final class Config
{
    public const REPO_ROOT = __DIR__ . '/../..';

    public static function get(string $name, ?string $default = null): ?string
    {
        $env = getenv($name);
        if (is_string($env) && $env !== '') {
            return $env;
        }
        static $file = null;
        if ($file === null) {
            $path = __DIR__ . '/../config.local.php';
            $loaded = is_file($path) ? require $path : [];
            $file = is_array($loaded) ? $loaded : [];
        }
        $value = $file[$name] ?? null;
        return is_string($value) && $value !== '' ? $value : $default;
    }

    public static function require(string $name): string
    {
        return self::get($name) ?? throw new RuntimeException("Missing configuration: $name");
    }

    /** Tenant workspaces. Refuses any directory inside the web root. */
    public static function dataDir(): string
    {
        $dir = rtrim(self::require('CRVIDEO_DATA_DIR'), '/');
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('CRVIDEO_DATA_DIR cannot be created.');
        }
        $real = (string) realpath($dir);
        $repo = (string) realpath(self::REPO_ROOT);
        if ($real === $repo || str_starts_with($real . '/', $repo . '/')) {
            throw new RuntimeException('CRVIDEO_DATA_DIR must be outside the web root.');
        }
        return $real;
    }
}
