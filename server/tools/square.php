<?php
// Square setup and maintenance.
//   php server/tools/square.php locations   list location ids
//   php server/tools/square.php setup       create the subscription plans (safe to repeat)
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';

try {
    switch ($argv[1] ?? '') {
        case 'locations':
            foreach (SquareClient::call('GET', '/v2/locations')['locations'] ?? [] as $l) {
                echo "{$l['id']}  {$l['name']}  {$l['currency']}\n";
            }
            break;
        case 'setup':
            foreach (Billing::setupCatalog() as $plan => $variation) {
                echo "$plan: $variation\n";
            }
            echo "Done.\n";
            break;
        default:
            fwrite(STDERR, "Usage: square.php locations|setup\n");
            exit(2);
    }
} catch (ApiError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
