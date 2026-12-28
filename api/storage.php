<?php
// Managed storage for broadcasters. Uploads go from the browser to the bucket.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

Http::api(
    static function (string $action): array {
        $user = Auth::requireUser();
        return match ($action) {
            'dashboard' => Storage::dashboard($user, $_GET['org_id'] ?? null),
            default => throw new ApiError('Unknown action.', 404),
        };
    },
    static function (string $action, array $body): array {
        $user = Auth::requireUser();
        RateLimit::hit('storage:' . $user['id'], 4000, 3600); // one request per uploaded part
        return match ($action) {
            'begin' => Storage::begin($user, $body),
            'part_url' => Storage::partUrl($user, $body),
            'complete' => Storage::complete($user, $body),
            'delete' => (array) Storage::remove($user, $body),
            default => throw new ApiError('Unknown action.', 404),
        };
    },
);
