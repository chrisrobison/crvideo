<?php
declare(strict_types=1);

/**
 * The few Square REST calls billing needs. The access token is never logged.
 * CRVIDEO_SQUARE_API_BASE overrides the host (used by the test double).
 */
final class SquareClient
{
    private const VERSION = '2026-12-16';

    public static function environment(): string
    {
        return Config::get('CRVIDEO_SQUARE_ENVIRONMENT') === 'production' ? 'production' : 'sandbox';
    }

    public static function configured(): bool
    {
        return (string) Config::get('CRVIDEO_SQUARE_ACCESS_TOKEN') !== '' && (string) Config::get('CRVIDEO_SQUARE_LOCATION_ID') !== '';
    }

    public static function call(string $method, string $path, ?array $body = null): array
    {
        if (!self::configured()) {
            throw new ApiError('Billing is not set up on this server.', 503);
        }
        $base = Config::get('CRVIDEO_SQUARE_API_BASE')
            ?: (self::environment() === 'production' ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com');
        $ch = curl_init(rtrim($base, '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Square-Version: ' . self::VERSION,
                'Authorization: Bearer ' . Config::get('CRVIDEO_SQUARE_ACCESS_TOKEN'),
                'Content-Type: application/json',
            ],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body === [] ? new stdClass() : $body));
        }
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $data = is_string($response) ? json_decode($response, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            $code = $data['errors'][0]['code'] ?? curl_error($ch);
            error_log("curtv square: $method $path failed ($status $code)");
            throw new ApiError('The payment provider could not complete that. Try again shortly.', 502);
        }
        return $data;
    }
}
