<?php
// Optional: keep a viewer's lineup with their account.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

Http::api(
    static fn (string $action): array => ['lineup' => Lineups::mine(Auth::requireUser())],
    static fn (string $action, array $body): array => (array) Lineups::sync(Auth::requireUser(), $body),
);
