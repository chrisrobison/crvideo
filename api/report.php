<?php
// Anonymous copyright and abuse reports. No session is involved, so there is no
// CSRF token to forge; submissions are rate limited by address.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        Http::json(405, ['ok' => false, 'error' => 'POST JSON only.']);
    }
    Http::json(200, ['ok' => true] + Complaints::submit(Http::body()));
} catch (ApiError $e) {
    Http::json($e->status, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('curtv report: ' . $e);
    Http::json(500, ['ok' => false, 'error' => 'Internal error.']);
}
