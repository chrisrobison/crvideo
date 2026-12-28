<?php
// GET ?action=session -> {user|null, csrf}. POST {action, ...} with X-CSRF-Token.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

Http::api(
    static function (string $action): array {
        if ($action !== 'session') {
            throw new ApiError('Unknown action.', 404);
        }
        $user = Auth::user();
        return ['user' => $user === null ? null : Auth::publicUser($user), 'csrf' => Http::csrfToken()];
    },
    static function (string $action, array $body): array {
        switch ($action) {
            case 'register':
                Auth::register($body);
                return ['message' => 'Check your email to finish signing up.'];
            case 'verify':
                Auth::verifyEmail($body);
                return ['message' => 'Email verified. You can sign in.'];
            case 'login':
                return ['user' => Auth::login($body), 'csrf' => Http::csrfToken()];
            case 'logout':
                Auth::logout();
                return ['csrf' => Http::csrfToken()];
            case 'request_reset':
                Auth::requestReset($body);
                return ['message' => 'If that address has an account, a reset link is on its way.'];
            case 'reset':
                Auth::resetPassword($body);
                return ['message' => 'Password changed. You can sign in.'];
        }
        throw new ApiError('Unknown action.', 404);
    },
);
