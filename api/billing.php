<?php
// Subscription management for organization owners.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

Http::api(
    static function (string $action): array {
        $user = Auth::requireUser();
        return match ($action) {
            'status' => Billing::status($user, $_GET['org_id'] ?? null, $_GET['kind'] ?? 'plan'),
            default => throw new ApiError('Unknown action.', 404),
        };
    },
    static function (string $action, array $body): array {
        $user = Auth::requireUser();
        RateLimit::hit('billing:' . $user['id'], 60, 3600);
        return match ($action) {
            'checkout' => Billing::checkout($user, $body),
            'cancel' => (array) Billing::cancel($user, $body),
            'change_plan' => (array) Billing::changePlan($user, $body),
            'refresh' => (function () use ($user, $body): array {
                $org = Orgs::authorize($user, $body['org_id'] ?? null, 'billing.manage');
                return ['plan' => Billing::sync((int) $org['id'])];
            })(),
            default => throw new ApiError('Unknown action.', 404),
        };
    },
);
