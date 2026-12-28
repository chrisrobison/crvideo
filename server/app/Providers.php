<?php
declare(strict_types=1);

/**
 * Media providers and what each can do. The scheduler only needs a title, a
 * duration and a "source"; everything provider-specific lives here and in the
 * player (channels/providers.js mirrors the capabilities).
 */
final class Providers
{
    public const CAPABILITIES = [
        'html5'    => ['embedded' => true,  'seek' => true,  'live' => false, 'synchronized' => true,  'external' => false],
        'hls'      => ['embedded' => true,  'seek' => true,  'live' => false, 'synchronized' => true,  'external' => false],
        'dash'     => ['embedded' => true,  'seek' => true,  'live' => false, 'synchronized' => true,  'external' => false],
        'youtube'  => ['embedded' => true,  'seek' => true,  'live' => false, 'synchronized' => true,  'external' => false],
        'live'     => ['embedded' => true,  'seek' => false, 'live' => true,  'synchronized' => true,  'external' => false],
        'external' => ['embedded' => false, 'seek' => false, 'live' => false, 'synchronized' => false, 'external' => true],
    ];

    /** Title links to subscription services: recommendations only, never played here. */
    private const EXTERNAL_HOSTS = [
        'netflix.com' => 'Netflix', 'primevideo.com' => 'Prime Video', 'amazon.com' => 'Prime Video',
        'hulu.com' => 'Hulu', 'disneyplus.com' => 'Disney+',
    ];

    /** A "source" object for a URL. Never contacts the URL. */
    public static function source(string $url, bool $live = false): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach (self::EXTERNAL_HOSTS as $domain => $service) {
            if ($host === $domain || str_ends_with($host, ".$domain")) {
                return ['provider' => 'external', 'service' => $service, 'url' => $url];
            }
        }
        if (!$live && preg_match('/(^|\.)(youtube\.com|youtu\.be)$/', $host)) {
            if (preg_match('#(?:youtu\.be/|[?&]v=|/embed/|/shorts/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])#', $url, $m) !== 1) {
                throw new ApiError('That YouTube link has no video id.');
            }
            return ['provider' => 'youtube', 'video_id' => $m[1], 'url' => "https://www.youtube.com/watch?v={$m[1]}"];
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $format = match (true) {
            preg_match('/\.(mp4|m4v|webm)$/i', $path) === 1 => 'html5',
            preg_match('/\.m3u8$/i', $path) === 1 => 'hls',
            preg_match('/\.mpd$/i', $path) === 1 => 'dash',
            default => null,
        };
        if ($format === null) {
            throw new ApiError('Use a YouTube link, a direct .mp4, .webm, .m3u8 or .mpd URL, or a title link from a supported subscription service.');
        }
        return $live ? ['provider' => 'live', 'format' => $format, 'url' => $url] : ['provider' => $format, 'url' => $url];
    }

    /** What goes in a schedule item's media_url: null when nothing plays here. */
    public static function mediaUrl(array $source): ?string
    {
        return in_array($source['provider'] ?? null, ['youtube', 'external'], true) ? null : ($source['url'] ?? null);
    }
}
