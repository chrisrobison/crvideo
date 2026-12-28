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
        // Only files this channel has on its schedule.
        $schedule = $channel === null ? null : Viewer::file($channel, 'channels/c/schedule.json');
        if ($schedule !== null && str_contains((string) json_encode($schedule), $asset)) {
            $url = Storage::deliveryUrl((int) $channel['org_id'], $channel['org_public_id'], $asset);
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
