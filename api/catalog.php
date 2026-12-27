<?php
// Public, anonymous, read-only: approved public channels, bundles and the
// default lineup for a region.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

header('Cache-Control: public, max-age=60');
try {
    if (($_GET['action'] ?? '') === 'default') {
        Http::json(200, ['lineup' => Lineups::defaultFor((string) ($_GET['region'] ?? '')), 'announcements' => Admin::announcements('everyone')]);
    }
    Http::json(200, Catalog::response($_GET));
} catch (Throwable $e) {
    error_log('curtv catalog: ' . $e);
    Http::json(500, ['error' => 'Internal error.']);
}
