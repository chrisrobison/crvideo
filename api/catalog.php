<?php
// Public, anonymous, read-only: approved public tenant channels.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

header('Cache-Control: public, max-age=60');
try {
    Http::json(200, ['channels' => Channels::catalog()]);
} catch (Throwable $e) {
    error_log('curtv catalog: ' . $e);
    Http::json(500, ['error' => 'Internal error.']);
}
