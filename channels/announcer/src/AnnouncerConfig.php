<?php
declare(strict_types=1);

// channels/announcer/src/AnnouncerConfig.php
//
// Resolves the effective announcer configuration for one channel: global
// defaults (config.php) -> optional local overrides (config.local.php,
// gitignored) -> environment variables (secrets/endpoints always win) ->
// the channel's own channels/<id>/announcer.json. A channel with no
// announcer.json at all resolves to "enabled": false and nothing else
// about it is ever consulted -- the single opt-in gate the whole feature
// is built around.

final class AnnouncerConfig
{
    /** @return array<string,mixed> */
    public static function resolve(string $channelId, string $channelsRoot, string $announcerRoot): array
    {
        $config = require $announcerRoot . '/config.php';

        $localPath = $announcerRoot . '/config.local.php';
        if (is_file($localPath)) {
            $local = require $localPath;
            if (is_array($local)) {
                $config = self::mergeDeep($config, $local);
            }
        }

        $systemEndpoint = is_string($config['tts']['endpoint'] ?? null) ? $config['tts']['endpoint'] : null;

        $channelPath = "$channelsRoot/$channelId/announcer.json";
        if (is_file($channelPath)) {
            $channelConfig = json_decode((string) file_get_contents($channelPath), true);
            if (is_array($channelConfig)) {
                // Never honor executable paths or bearer tokens from per-channel JSON.
                if (isset($channelConfig['writer']) && is_array($channelConfig['writer'])) {
                    unset($channelConfig['writer']['bin']);
                }
                if (isset($channelConfig['tts']) && is_array($channelConfig['tts'])) {
                    unset($channelConfig['tts']['authToken']);
                }
                $config = self::mergeDeep($config, $channelConfig);
            }
        } else {
            // No per-channel opt-in file: force disabled regardless of the
            // global default, so a future change to config.php's own
            // "enabled" default can never silently turn this on for every
            // channel that has never configured it.
            $config['enabled'] = false;
        }

        // Track which endpoint the system/local authToken belongs to before
        // applying env overrides (which always take highest precedence).
        if (isset($config['tts']) && is_array($config['tts'])) {
            $config['tts']['_authTokenEndpoint'] = $systemEndpoint;
            $effectiveEndpoint = is_string($config['tts']['endpoint'] ?? null) ? $config['tts']['endpoint'] : null;
            if ($systemEndpoint !== null && $effectiveEndpoint !== null
                && !self::sameOrigin($systemEndpoint, $effectiveEndpoint)) {
                unset($config['tts']['authToken']);
            }
        }

        $envEndpoint = (string) (getenv('KOKORO_ENDPOINT') ?: '');
        $config = self::applyEnvOverrides($config);
        if ($envEndpoint !== '' && isset($config['tts']) && is_array($config['tts'])) {
            $config['tts']['_authTokenEndpoint'] = $envEndpoint;
        }

        if (isset($config['mediaRoot'])) {
            self::validateMediaRoot($config['mediaRoot']);
        }

        return $config;
    }

    private static function validateMediaRoot(mixed $mediaRoot): void
    {
        if (!is_string($mediaRoot) || $mediaRoot === '') {
            throw new InvalidArgumentException('Invalid mediaRoot: must be a non-empty relative path.');
        }
        if (str_contains($mediaRoot, "\0") || str_contains($mediaRoot, '\\') || str_starts_with($mediaRoot, '/')) {
            throw new InvalidArgumentException("Invalid mediaRoot: '$mediaRoot' must be a relative POSIX path.");
        }
        foreach (explode('/', $mediaRoot) as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException("Invalid mediaRoot: '$mediaRoot' may not contain '..'.");
            }
        }
    }

    private static function sameOrigin(string $a, string $b): bool
    {
        $pa = parse_url($a);
        $pb = parse_url($b);
        if (!is_array($pa) || !is_array($pb)) {
            return false;
        }
        $sa = strtolower((string) ($pa['scheme'] ?? ''));
        $sb = strtolower((string) ($pb['scheme'] ?? ''));
        $ha = strtolower((string) ($pa['host'] ?? ''));
        $hb = strtolower((string) ($pb['host'] ?? ''));
        $portA = (int) ($pa['port'] ?? ($sa === 'https' ? 443 : 80));
        $portB = (int) ($pb['port'] ?? ($sb === 'https' ? 443 : 80));
        return $sa === $sb && $ha === $hb && $portA === $portB;
    }

    /** @return array<string,mixed> */
    private static function applyEnvOverrides(array $config): array
    {
        $endpoint = (string) (getenv('KOKORO_ENDPOINT') ?: '');
        if ($endpoint !== '') {
            $config['tts']['endpoint'] = $endpoint;
        }
        $authToken = (string) (getenv('KOKORO_AUTH_TOKEN') ?: '');
        if ($authToken !== '') {
            $config['tts']['authToken'] = $authToken;
        }
        $timeout = (string) (getenv('KOKORO_TIMEOUT_SECONDS') ?: '');
        if ($timeout !== '' && is_numeric($timeout)) {
            $config['tts']['timeoutSeconds'] = (int) $timeout;
        }
        $claudeBin = (string) (getenv('CLAUDE_CLI_BIN') ?: '');
        if ($claudeBin !== '') {
            $config['writer']['bin'] = $claudeBin;
        }
        $claudeModel = (string) (getenv('CLAUDE_CLI_MODEL') ?: '');
        if ($claudeModel !== '') {
            $config['writer']['model'] = $claudeModel;
        }
        return $config;
    }

    /**
     * Recursive associative-array merge: $override's scalar/list values
     * replace $base's; nested associative arrays merge key-by-key. A
     * channel's announcer.json therefore only needs to mention the keys
     * it actually wants to change (e.g. just "voice"), not repeat every
     * default -- same "override only what you care about" posture as
     * continuity.json's "defaults" merging (ContinuityResolver.php).
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $override
     * @return array<string,mixed>
     */
    public static function mergeDeep(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = self::mergeDeep($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }
}
