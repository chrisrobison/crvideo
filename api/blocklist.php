<?php
// Public: identifiers of media CURTV has taken down, so the player can skip it
// on channels served as static files.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

header('Cache-Control: public, max-age=60');
try {
    // Only public URL and YouTube identifiers not exclusive to private/unlisted tenant channels;
    // upload ids and private tenant URLs stay private (tenant channels are filtered server-side by view.php).
    $rows = Db::all(
        "SELECT bk.canonical_key
         FROM blocked_keys bk
         WHERE (bk.canonical_key LIKE 'youtube:%' OR bk.canonical_key LIKE 'url:%')
           AND (
             NOT EXISTS (SELECT 1 FROM content_items ci WHERE ci.key_hash = bk.key_hash)
             OR EXISTS (
               SELECT 1 FROM content_items ci
               JOIN channels c ON c.org_id = ci.org_id
               WHERE ci.key_hash = bk.key_hash AND c.visibility = 'public'
             )
           )",
    );
    Http::json(200, ['keys' => array_column($rows, 'canonical_key')]);
} catch (Throwable $e) {
    error_log('curtv blocklist: ' . $e->getMessage());
    Http::json(500, ['error' => 'Internal error.']);
}
