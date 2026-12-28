<?php
// Anonymous viewing counts from the player. No session, no cookie.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        Http::json(405, ['ok' => false]);
    }
    Metrics::record(json_decode((string) file_get_contents('php://input', false, null, 0, 2000), true) ?: []);
    http_response_code(204);
} catch (ApiError $e) {
    Http::json($e->status, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('curtv metrics: ' . $e->getMessage());
    Http::json(500, ['ok' => false]);
}
