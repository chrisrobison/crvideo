<?php
declare(strict_types=1);

// channels/announcer/src/KokoroHttpTtsProvider.php
//
// Real TTS adapter: POSTs to a persistent Kokoro HTTP service (see
// tools/kokoro-server/ -- runs locally for CPU-only inference, or on a
// remote machine such as an Apple Silicon Mac mini; either way this
// class only ever knows a URL, a timeout, and an optional bearer token,
// matching spec section 4's "local vs remote is just an endpoint"
// requirement). Writes the response body to a `.part` temp file and only
// `rename()`s it into place once curl reports full success -- the same
// atomic-write posture as server/download-cache.php's downloadToFile().

final class KokoroHttpTtsProvider implements TtsProviderInterface
{
    public function __construct(
        private string $endpoint,
        private int $timeoutSeconds = 20,
        private ?string $authToken = null,
    ) {
    }

    public function synthesize(string $text, string $voice, float $speed, string $language, string $destWavPath): array
    {
        $endpointError = self::validateEndpoint($this->endpoint);
        if ($endpointError !== null) {
            return ['wavPath' => null, 'sampleRate' => null, 'durationSeconds' => null, 'error' => $endpointError];
        }
        $url = rtrim($this->endpoint, '/') . '/synthesize';
        $body = json_encode(['text' => $text, 'voice' => $voice, 'speed' => $speed, 'lang' => $language], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $tmpPath = $destWavPath . '.part';
        $fh = @fopen($tmpPath, 'wb');
        if ($fh === false) {
            return ['wavPath' => null, 'sampleRate' => null, 'durationSeconds' => null, 'error' => "Could not open $tmpPath for writing."];
        }

        $responseHeaders = [];
        $headers = ['Content-Type: application/json'];
        if ($this->authToken !== null && $this->authToken !== '') {
            $headers[] = "Authorization: Bearer {$this->authToken}";
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_HEADERFUNCTION => function ($curlHandle, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $ok = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);

        if (!$ok || $status !== 200) {
            $body = is_file($tmpPath) ? (string) @file_get_contents($tmpPath) : '';
            @unlink($tmpPath);
            $detail = $err !== '' ? $err : trim($body);
            return ['wavPath' => null, 'sampleRate' => null, 'durationSeconds' => null, 'error' => "Kokoro request failed (HTTP $status): $detail"];
        }
        if (!is_file($tmpPath) || filesize($tmpPath) === 0) {
            @unlink($tmpPath);
            return ['wavPath' => null, 'sampleRate' => null, 'durationSeconds' => null, 'error' => 'Kokoro returned an empty response body.'];
        }

        if (!rename($tmpPath, $destWavPath)) {
            @unlink($tmpPath);
            return ['wavPath' => null, 'sampleRate' => null, 'durationSeconds' => null, 'error' => "Failed to finalize $destWavPath."];
        }

        $sampleRate = isset($responseHeaders['x-sample-rate']) && is_numeric($responseHeaders['x-sample-rate'])
            ? (int) $responseHeaders['x-sample-rate'] : null;
        $duration = isset($responseHeaders['x-audio-duration-seconds']) && is_numeric($responseHeaders['x-audio-duration-seconds'])
            ? (float) $responseHeaders['x-audio-duration-seconds'] : null;

        return ['wavPath' => $destWavPath, 'sampleRate' => $sampleRate, 'durationSeconds' => $duration, 'error' => null];
    }

    /**
     * Validates a Kokoro TTS endpoint URL. Allows loopback (for local Kokoro)
     * or public IPs only; rejects credentials, non-HTTP(S) schemes, and private
     * / link-local / cloud metadata addresses.
     *
     * @return string|null Error message if invalid, null if safe.
     */
    public static function validateEndpoint(string $endpoint): ?string
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts)) {
            return 'Kokoro endpoint is not a valid URL.';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return 'Kokoro endpoint must use http or https.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Kokoro endpoint may not contain embedded credentials.';
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            return 'Kokoro endpoint is missing a host.';
        }
        if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isAllowedRemoteIp($host) ? null : "Kokoro endpoint IP ($host) is not allowed.";
        }
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        if (function_exists('dns_get_record')) {
            $v6 = @dns_get_record($host, DNS_AAAA);
            if (is_array($v6)) {
                foreach ($v6 as $rec) {
                    if (is_string($rec['ipv6'] ?? null)) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            return "Kokoro endpoint host ($host) could not be resolved.";
        }
        foreach ($ips as $ip) {
            if (!self::isAllowedRemoteIp($ip)) {
                return "Kokoro endpoint host ($host) resolved to disallowed IP ($ip).";
            }
        }
        return null;
    }

    private static function isAllowedRemoteIp(string $ip): bool
    {
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $mapped = substr($ip, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $mapped;
            }
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long !== false && (($long & 0xFFC00000) === 0x64400000 || ($long & 0xFF000000) === 0x00000000)) {
                return false; // 100.64.0.0/10 CGNAT or 0.0.0.0/8
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function resolveAuthToken(array $ttsConfig, string $endpoint): ?string
    {
        $token = is_string($ttsConfig['authToken'] ?? null) ? $ttsConfig['authToken'] : null;
        if ($token === null || $token === '') {
            return null;
        }
        $bound = $ttsConfig['_authTokenEndpoint'] ?? null;
        if (is_string($bound) && $bound !== '' && !self::sameOrigin($bound, $endpoint)) {
            return null;
        }
        return $token;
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

    public static function fromConfig(array $ttsConfig): self
    {
        $endpoint = is_string($ttsConfig['endpoint'] ?? null) ? $ttsConfig['endpoint'] : 'http://127.0.0.1:8178';
        $timeout = is_numeric($ttsConfig['timeoutSeconds'] ?? null) ? (int) $ttsConfig['timeoutSeconds'] : 20;
        $token = self::resolveAuthToken($ttsConfig, $endpoint);
        return new self($endpoint, $timeout, $token);
    }

    /**
     * GET <endpoint>/voices (see tools/kokoro-server/server.py's do_GET) --
     * used only by the admin UI's voice picker (server/announcer-
     * admin.php), never by the generation pipeline itself. Never throws:
     * an unreachable/misconfigured server just means the admin UI falls
     * back to a plain text input instead of a populated dropdown.
     *
     * @param array<string,mixed> $ttsConfig
     * @return array{voices: list<string>, error: ?string}
     */
    public static function listVoices(array $ttsConfig, int $timeoutSeconds = 10): array
    {
        $endpoint = is_string($ttsConfig['endpoint'] ?? null) ? $ttsConfig['endpoint'] : 'http://127.0.0.1:8178';
        $endpointError = self::validateEndpoint($endpoint);
        if ($endpointError !== null) {
            return ['voices' => [], 'error' => $endpointError];
        }
        $token = self::resolveAuthToken($ttsConfig, $endpoint);
        $url = rtrim($endpoint, '/') . '/voices';

        $headers = [];
        if ($token !== null && $token !== '') {
            $headers[] = "Authorization: Bearer $token";
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status !== 200) {
            return ['voices' => [], 'error' => $err !== '' ? $err : "Kokoro /voices request failed (HTTP $status)."];
        }
        $decoded = json_decode((string) $body, true);
        $list = is_array($decoded['voices'] ?? null) ? $decoded['voices'] : [];
        $voices = array_values(array_filter($list, 'is_string'));
        sort($voices);
        return ['voices' => $voices, 'error' => null];
    }
}
