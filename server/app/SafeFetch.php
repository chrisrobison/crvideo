<?php
declare(strict_types=1);

/**
 * Outbound requests to URLs that users supplied. Only public http(s) on ports
 * 80/443; every redirect hop is checked again, and the connection is pinned to
 * the address that was checked, so DNS cannot change between check and use.
 */
final class SafeFetch
{
    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // Ranges the filter lets through: carrier NAT, mapped/translated IPv6.
        if (preg_match('/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip) === 1) {
            return false;
        }
        return preg_match('/^(::ffff:|64:ff9b:|::$|::1$|2002:)/i', $ip) !== 1;
    }

    /** @return array{0:string,1:int,2:string} host, port, checked address */
    public static function check(string $url): array
    {
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || !in_array($port, [80, 443], true) || isset($p['user']) || isset($p['pass'])) {
            throw new ApiError('That address cannot be fetched.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $ips = gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                $ips[] = $r['ipv6'];
            }
        }
        if ($ips === [] || array_filter($ips, static fn (string $ip) => !self::isPublicIp($ip)) !== []) {
            throw new ApiError('That address cannot be fetched.');
        }
        return [$host, $port, $ips[0]];
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    public static function request(string $url, string $method = 'GET', int $maxBytes = 5_000_000, int $redirects = 3): array
    {
        for ($hop = 0; $hop <= $redirects; $hop++) {
            [$host, $port, $ip] = self::check($url);
            $headers = [];
            $body = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_NOBODY => $method === 'HEAD',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
                CURLOPT_PROXY => '', // a proxy would do its own resolution and undo the pin
                CURLOPT_USERAGENT => 'CURTV-check/1.0',
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                    [$name, $value] = explode(':', $line, 2) + [1 => null];
                    if ($value !== null) {
                        $headers[strtolower(trim($name))] = trim($value);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                    $body .= $chunk;
                    return strlen($body) > $maxBytes ? 0 : strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($ok === false) {
                throw new ApiError('That address could not be fetched.', 502);
            }
            if ($status >= 300 && $status < 400 && isset($headers['location'])) {
                $next = $headers['location'];
                if (!preg_match('#^https?://#i', $next)) {
                    $base = parse_url($url);
                    $next = "{$base['scheme']}://{$base['host']}" . (isset($base['port']) ? ":{$base['port']}" : '') . '/' . ltrim($next, '/');
                }
                $url = $next;
                continue;
            }
            return ['status' => $status, 'headers' => $headers, 'body' => $body];
        }
        throw new ApiError('Too many redirects.', 502);
    }
}
