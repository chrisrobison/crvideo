<?php
// Playback gateway for managed storage: media.php/<key>/<asset id>.<ext>.
// Checks the channel's visibility, then redirects to a short-lived bucket URL.
// The media itself never passes through this server.

declare(strict_types=1);

require __DIR__ . '/server/app/bootstrap.php';

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');

try {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
        || preg_match('#^/([a-z0-9-]{32,34})/([0-9a-f]{32})\.[a-z0-9]{2,4}$#', (string) ($_SERVER['PATH_INFO'] ?? ''), $m) !== 1) {
        Http::json(404, ['error' => 'Not found.']);
    }
    [, $key, $asset] = $m;
    $user = null;
    if (isset($_COOKIE['curtv_session'])) {
        Http::startSession();
        $user = Auth::user();
        session_write_close();
    }
    $url = null;
    if (str_starts_with($key, 'o-')) {
        if ($user !== null) {
            $org = Orgs::authorize($user, substr($key, 2), 'channel.view');
            $url = Storage::deliveryUrl((int) $org['id'], $org['public_id'], $asset);
        }
    } else {
        $channel = Viewer::resolve($key, $user);
        if ($channel !== null) {
            if ((int) ($channel['assets_indexed'] ?? 0) === 0) {
                $ws = Orgs::workspace($channel['org_public_id']);
                $rawPath = "$ws/channels/{$channel['slug']}/schedule.json";
                $rawSchedule = is_file($rawPath) ? json_decode((string) file_get_contents($rawPath), true) : null;
                Studio::syncChannelAssets((int) $channel['id'], is_array($rawSchedule) ? $rawSchedule : []);
            }
            $inSchedule = Db::one('SELECT 1 FROM channel_assets WHERE channel_id = ? AND asset_public_id = ?', [$channel['id'], $asset]) !== null;
            $allowed = $inSchedule && !Moderation::isBlocked("asset:$asset");
            if ($allowed) {
                $meta = Db::one('SELECT etag, bytes FROM media_assets WHERE public_id = ? AND org_id = ?', [$asset, $channel['org_id']]);
                if ($meta !== null && ($meta['etag'] ?? null) !== null && Moderation::isBlocked("file:{$meta['etag']}:{$meta['bytes']}")) {
                    $allowed = false;
                }
            }
            if ($allowed && $channel['visibility'] === 'public') {
                $item = Db::one(
                    "SELECT state FROM content_items WHERE org_id = ? AND key_hash = ?",
                    [$channel['org_id'], hash('sha256', "asset:$asset")],
                );
                $allowed = ($item['state'] ?? null) === 'approved';
            }
            if ($allowed) {
                $url = Storage::deliveryUrl((int) $channel['org_id'], $channel['org_public_id'], $asset);
            }
        }
    }
    if ($url === null) {
        Http::json(404, ['error' => 'Not found.']);
    }
    header("Location: $url", true, 302);
} catch (ApiError $e) {
    Http::json($e->status, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('curtv media: ' . $e->getMessage());
    Http::json(500, ['error' => 'Internal error.']);
}
