<?php
// Viewer gateway for tenant channels: view.php/<key>/channels/c/<file>.json and
// view.php/<key>/series/<id>/series.json. The layout mirrors the repo so the
// player's relative catalog references resolve unchanged. See docs/accounts.md.

declare(strict_types=1);

require __DIR__ . '/server/app/bootstrap.php';

header('X-Robots-Tag: noindex');
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

try {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
        Http::json(405, ['error' => 'GET only.']);
    }
    $parts = explode('/', ltrim((string) ($_SERVER['PATH_INFO'] ?? ''), '/'), 2);
    $user = null;
    if (isset($_COOKIE['curtv_session'])) { // anonymous viewers never get a cookie
        Http::startSession();
        $user = Auth::user();
        session_write_close();
    }
    $data = null;
    $logo = null;
    if (count($parts) === 2 && preg_match('/^o-([0-9a-f]{32})$/', $parts[0], $m) === 1) {
        if ($user !== null) {
            Orgs::authorize($user, $m[1], 'channel.view'); // throws 404 for non-members
            $data = Viewer::studioFile($m[1], $parts[1]);
            if ($data === null && preg_match('#^channels/([^/]+)/(logo-[^/]+)$#', $parts[1], $l) === 1) {
                $logo = Viewer::logo($m[1], $l[1], $l[2]);
            }
        }
    } elseif (count($parts) === 2) {
        $channel = Viewer::resolve($parts[0], $user);
        if ($channel !== null && preg_match('#^channels/c/(logo-[^/]+)$#', $parts[1], $l) === 1) {
            $logo = Viewer::logo($channel['org_public_id'], $channel['slug'], $l[1]);
        } elseif ($channel !== null) {
            $data = Viewer::file($channel, $parts[1]);
        }
    }
    if ($logo !== null) {
        header('Content-Type: ' . ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][pathinfo($logo, PATHINFO_EXTENSION)]);
        header('X-Content-Type-Options: nosniff');
        readfile($logo);
        exit;
    }
    if ($data === null) {
        Http::json(404, ['error' => 'Not found.']);
    }
    Http::json(200, $data);
} catch (ApiError $e) {
    Http::json($e->status, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('curtv view: ' . $e);
    Http::json(500, ['error' => 'Internal error.']);
}
