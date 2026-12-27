<?php
// Public: identifiers of media CURTV has taken down, so the player can skip it
// on channels served as static files.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

header('Cache-Control: public, max-age=60');
try {
    // Only public URL and YouTube identifiers; upload ids stay private.
    Http::json(200, ['keys' => array_column(Db::all("SELECT canonical_key FROM blocked_keys WHERE canonical_key LIKE 'youtube:%' OR canonical_key LIKE 'url:%'"), 'canonical_key')]);
} catch (Throwable $e) {
    error_log('curtv blocklist: ' . $e->getMessage());
    Http::json(500, ['error' => 'Internal error.']);
}
