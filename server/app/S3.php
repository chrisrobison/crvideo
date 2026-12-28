<?php
declare(strict_types=1);

/**
 * Minimal S3-compatible client (AWS Signature V4) for Cloudflare R2.
 * Media bytes go between the browser and the bucket through presigned URLs;
 * this server only signs, lists, heads and deletes, and reads small ranges.
 * Presigned URLs are secrets: never log them.
 */
final class S3
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $bucket,
        private readonly string $accessKey,
        private readonly string $secretKey,
        private readonly string $region = 'auto',
        private readonly bool $virtualHost = false,
    ) {
    }

    public static function configured(): bool
    {
        foreach (['CRVIDEO_R2_ENDPOINT', 'CRVIDEO_R2_BUCKET', 'CRVIDEO_R2_ACCESS_KEY_ID', 'CRVIDEO_R2_SECRET_ACCESS_KEY'] as $key) {
            if ((string) Config::get($key) === '') {
                return false;
            }
        }
        return true;
    }

    public static function fromConfig(?string $bucket = null): self
    {
        if (!self::configured()) {
            throw new ApiError('Managed storage is not set up on this server.', 503);
        }
        return new self(
            rtrim((string) Config::get('CRVIDEO_R2_ENDPOINT'), '/'),
            $bucket ?? (string) Config::get('CRVIDEO_R2_BUCKET'),
            (string) Config::get('CRVIDEO_R2_ACCESS_KEY_ID'),
            (string) Config::get('CRVIDEO_R2_SECRET_ACCESS_KEY'),
            (string) (Config::get('CRVIDEO_R2_REGION') ?: 'auto'),
        );
    }

    private static function encode(string $value, bool $keepSlash = false): string
    {
        $out = rawurlencode($value);
        return $keepSlash ? str_replace('%2F', '/', $out) : $out;
    }

    /** @return array{0:string,1:string,2:string} base URL, host header, canonical path */
    private function target(string $key): array
    {
        $parts = parse_url($this->endpoint);
        $host = $parts['host'] . (isset($parts['port']) ? ":{$parts['port']}" : '');
        if ($this->virtualHost) {
            $host = "{$this->bucket}.$host";
            $path = '/' . self::encode($key, true);
        } else {
            $path = '/' . self::encode($this->bucket) . ($key === '' ? '' : '/' . self::encode($key, true));
        }
        return ["{$parts['scheme']}://$host", $host, $path];
    }

    private function signature(string $canonical, string $date, string $scope): string
    {
        $key = hash_hmac('sha256', substr($date, 0, 8), 'AWS4' . $this->secretKey, true);
        foreach ([$this->region, 's3', 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        return hash_hmac('sha256', "AWS4-HMAC-SHA256\n$date\n$scope\n" . hash('sha256', $canonical), $key);
    }

    private static function query(array $params): string
    {
        ksort($params, SORT_STRING);
        return implode('&', array_map(static fn ($k, $v) => self::encode((string) $k) . '=' . self::encode((string) $v), array_keys($params), $params));
    }

    /**
     * A time-limited URL. $headers are part of the signature, so the client must
     * send exactly these (used to fix an upload's size and type).
     */
    public function presign(string $method, string $key, int $expires, array $params = [], array $headers = [], ?int $now = null): string
    {
        [$base, $host, $path] = $this->target($key);
        $date = gmdate('Ymd\THis\Z', $now ?? time());
        $scope = substr($date, 0, 8) . "/{$this->region}/s3/aws4_request";
        $headers = array_change_key_case($headers) + ['host' => $host];
        ksort($headers, SORT_STRING);
        $signed = implode(';', array_keys($headers));
        $query = self::query($params + [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$this->accessKey}/$scope",
            'X-Amz-Date' => $date,
            'X-Amz-Expires' => $expires,
            'X-Amz-SignedHeaders' => $signed,
        ]);
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= "$name:" . trim((string) $value) . "\n";
        }
        $signature = $this->signature("$method\n$path\n$query\n$lines\n$signed\nUNSIGNED-PAYLOAD", $date, $scope);
        return "$base$path?$query&X-Amz-Signature=$signature";
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    public function send(string $method, string $key, array $params = [], string $body = '', array $headers = []): array
    {
        $url = $this->presign($method, $key, 300, $params, $headers);
        $ch = curl_init($url);
        $response = [];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$response): int {
                [$name, $value] = explode(':', $line, 2) + [1 => null];
                if ($value !== null) {
                    $response[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'PUT' || $method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status === 0 || $status >= 500) {
            error_log("curtv storage: $method failed ($status " . curl_error($ch) . ')');
            throw new ApiError('Storage is unavailable. Try again shortly.', 502);
        }
        return ['status' => $status, 'headers' => $response, 'body' => (string) $out];
    }

    /** @return array{size:int,type:string,etag:string}|null */
    public function head(string $key): ?array
    {
        $r = $this->send('HEAD', $key);
        return $r['status'] === 200 ? ['size' => (int) ($r['headers']['content-length'] ?? -1), 'type' => $r['headers']['content-type'] ?? '', 'etag' => trim($r['headers']['etag'] ?? '', '"')] : null;
    }

    public function delete(string $key): void
    {
        $this->send('DELETE', $key);
    }

    public function put(string $key, string $body, string $type): void
    {
        $r = $this->send('PUT', $key, [], $body, ['content-type' => $type]);
        if ($r['status'] !== 200) {
            throw new ApiError('Storage refused the file.', 502);
        }
    }

    public function createMultipart(string $key, string $type): string
    {
        $r = $this->send('POST', $key, ['uploads' => ''], '', ['content-type' => $type]);
        if ($r['status'] !== 200 || preg_match('#<UploadId>([^<]+)</UploadId>#', $r['body'], $m) !== 1) {
            throw new ApiError('Storage could not start the upload.', 502);
        }
        return html_entity_decode($m[1], ENT_XML1);
    }

    /** @param list<array{number:int,etag:string}> $parts */
    public function completeMultipart(string $key, string $uploadId, array $parts): bool
    {
        usort($parts, static fn (array $a, array $b) => $a['number'] <=> $b['number']);
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $p) {
            $xml .= "<Part><PartNumber>{$p['number']}</PartNumber><ETag>" . htmlspecialchars($p['etag'], ENT_XML1) . '</ETag></Part>';
        }
        $r = $this->send('POST', $key, ['uploadId' => $uploadId], "$xml</CompleteMultipartUpload>", ['content-type' => 'application/xml']);
        return $r['status'] === 200 && !str_contains($r['body'], '<Error>');
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        $this->send('DELETE', $key, ['uploadId' => $uploadId]);
    }

    /** @return array<string,int> key => size */
    public function list(string $prefix): array
    {
        $out = [];
        $token = null;
        do {
            $r = $this->send('GET', '', ['list-type' => '2', 'prefix' => $prefix] + ($token === null ? [] : ['continuation-token' => $token]));
            $xml = $r['status'] === 200 ? @simplexml_load_string($r['body']) : false;
            if ($xml === false) {
                throw new ApiError('Storage listing failed.', 502);
            }
            foreach ($xml->Contents as $item) {
                $out[(string) $item->Key] = (int) $item->Size;
            }
            $token = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
        } while ($token !== null);
        return $out;
    }
}
