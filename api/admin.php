<?php
// Platform administration. Every action checks the platform role on the server.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

Http::api(
    static fn (string $action): array => Admin::get(Auth::requireUser(), $action, $_GET),
    static fn (string $action, array $body): array => Admin::post(Auth::requireUser(), $action, $body),
);
