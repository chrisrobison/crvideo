<?php
// Square webhook receiver. Authenticity comes from the HMAC signature, not from a session.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        Http::json(405, ['error' => 'POST only.']);
    }
    $body = (string) file_get_contents('php://input', false, null, 0, 262144);
    if (!Billing::verifySignature($body, (string) ($_SERVER['HTTP_X_SQUARE_HMACSHA256_SIGNATURE'] ?? ''))) {
        Http::json(401, ['error' => 'Bad signature.']);
    }
    $event = json_decode($body, true);
    Http::json(200, ['result' => Billing::handleEvent(is_array($event) ? $event : [])]);
} catch (ApiError $e) {
    Http::json($e->status, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('curtv webhook: ' . $e->getMessage());
    Http::json(500, ['error' => 'Internal error.']); // Square retries
}
