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
    $channel = count($parts) === 2 ? Viewer::resolve($parts[0], $user) : null;
    $data = $channel === null ? null : Viewer::file($channel, $parts[1]);
    if ($data === null) {
        Http::json(404, ['error' => 'Not found.']);
    }
    Http::json(200, $data);
} catch (Throwable $e) {
    error_log('curtv view: ' . $e);
    Http::json(500, ['error' => 'Internal error.']);
}
