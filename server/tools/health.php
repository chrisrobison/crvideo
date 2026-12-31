#!/usr/bin/env php
<?php
// For monitoring: prints the checks and exits 1 when something needs attention.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

try {
    $health = Health::check();
} catch (Throwable $e) {
    fwrite(STDERR, "unhealthy: {$e->getMessage()}\n");
    exit(1);
}
echo json_encode($health, JSON_PRETTY_PRINT), "\n";
exit($health['ok'] ? 0 : 1);
