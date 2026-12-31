<?php
declare(strict_types=1);

/**
 * Subscriptions through Square. Square is the source of truth: webhooks only
 * say "something changed", and sync() then reads the current state from the
 * API, so duplicate or out-of-order deliveries cannot corrupt anything.
 *
 * organizations.plan is the effective entitlement: a manual override, else a
 * paid subscription (including its grace period), else "personal". Nothing is
 * ever deleted when an entitlement ends; over-limit creation and public
 * listing are what stop.
 */
final class Billing
{
    /** Two independent products: the broadcasting plan and managed storage. */
    public const KINDS = ['plan' => ['config' => 'plans.php', 'column' => 'plan', 'none' => 'personal'],
        'storage' => ['config' => 'storage-plans.php', 'column' => 'storage_plan', 'none' => 'none']];

    private static function plans(string $kind = 'plan'): array
    {
        return require __DIR__ . '/../config/' . self::KINDS[$kind]['config'];
    }

    private static function kindOf(string $plan): string
    {
        return str_starts_with($plan, 'storage_') ? 'storage' : 'plan';
    }

    private static function graceSeconds(): int
    {
        return max(0, (int) (Config::get('CRVIDEO_BILLING_GRACE_DAYS') ?? 14)) * 86400;
    }

    private static function row(int $orgId, string $kind = 'plan'): array
    {
        Db::run('INSERT IGNORE INTO org_billing (org_id, kind) VALUES (?, ?)', [$orgId, $kind]);
        return Db::one('SELECT * FROM org_billing WHERE org_id = ? AND kind = ?', [$orgId, $kind]);
    }

    public static function status(array $user, mixed $orgId, mixed $kind = 'plan'): array
    {
        $org = Orgs::authorize($user, $orgId, 'billing.manage');
        $kind = self::kind($kind);
        $b = self::row((int) $org['id'], $kind);
        return [
            'available' => SquareClient::configured(),
            'plan' => $org[self::KINDS[$kind]['column']],
            'subscribed_plan' => $b['subscribed_plan'],
            'status' => $b['subscription_status'],
            'charged_through' => $b['charged_through'],
            'cancel_date' => $b['cancel_date'],
            'past_due_until' => $b['past_due_since'] === null ? null : (int) $b['past_due_since'] + self::graceSeconds(),
            'complimentary' => self::overrideActive($b) ? $b['override_plan'] : null,
            'plans' => array_map(static fn (array $p) => array_diff_key($p, ['ai_writer' => 1]), self::plans($kind)),
        ];
    }

    private static function kind(mixed $kind): string
    {
        return is_string($kind) && isset(self::KINDS[$kind]) ? $kind : 'plan';
    }

    private static function overrideActive(array $b): bool
    {
        return $b['override_plan'] !== null && ($b['override_until'] === null || (int) $b['override_until'] > time());
    }

    private static function subscriptionPays(array $b): bool
    {
        if ($b['subscribed_plan'] === null) {
            return false;
        }
        if ($b['past_due_since'] !== null) {
            return (int) $b['past_due_since'] + self::graceSeconds() > time();
        }
        return match ($b['subscription_status']) {
            'ACTIVE', 'PENDING' => true,
            // A cancelled subscription keeps what was already paid for.
            'CANCELED' => $b['charged_through'] !== null && $b['charged_through'] >= gmdate('Y-m-d'),
            default => false,
        };
    }

    public static function refreshPlan(int $orgId, string $kind = 'plan'): string
    {
        $b = self::row($orgId, $kind);
        $column = self::KINDS[$kind]['column']; // fixed names, never user input
        $plan = self::overrideActive($b) ? $b['override_plan'] : (self::subscriptionPays($b) ? $b['subscribed_plan'] : self::KINDS[$kind]['none']);
        if (Db::run("UPDATE organizations SET $column = ? WHERE id = ? AND $column <> ?", [$plan, $orgId, $plan])->rowCount() === 1) {
            Audit::log('billing.plan', null, $orgId, $plan);
        }
        return $plan;
    }

    /** Complimentary or negotiated access; null plan removes it. */
    public static function override(int $orgId, ?string $plan, ?int $until, ?string $reason, ?int $actorId = null, string $kind = 'plan'): void
    {
        $kind = $plan === null ? $kind : self::kindOf($plan);
        if ($plan !== null && !isset(self::plans($kind)[$plan])) {
            throw new ApiError('Unknown plan.');
        }
        self::row($orgId, $kind);
        Db::run('UPDATE org_billing SET override_plan = ?, override_until = ?, override_reason = ? WHERE org_id = ? AND kind = ?', [$plan, $until, $reason, $orgId, $kind]);
        Audit::log('billing.override', $actorId, $orgId, ($plan ?? 'none') . ($reason === null ? '' : " ($reason)"));
        self::refreshPlan($orgId, $kind);
    }

    /** Creates the Square plan and monthly variation for every paid plan. Safe to repeat. */
    public static function setupCatalog(): array
    {
        $env = SquareClient::environment();
        $made = [];
        foreach (self::plans() + self::plans('storage') as $key => $plan) {
            if ($plan['price_usd'] <= 0 || Db::one('SELECT 1 FROM square_plans WHERE environment = ? AND plan = ? AND price_usd = ?', [$env, $key, $plan['price_usd']])) {
                continue;
            }
            $object = SquareClient::call('POST', '/v2/catalog/object', [
                'idempotency_key' => "curtv-plan-$key-{$plan['price_usd']}",
                'object' => ['type' => 'SUBSCRIPTION_PLAN', 'id' => '#plan', 'subscription_plan_data' => ['name' => "CURTV {$plan['label']}", 'all_items' => false]],
            ])['catalog_object'];
            $variation = SquareClient::call('POST', '/v2/catalog/object', [
                'idempotency_key' => "curtv-var-$key-{$plan['price_usd']}",
                'object' => ['type' => 'SUBSCRIPTION_PLAN_VARIATION', 'id' => '#var', 'subscription_plan_variation_data' => [
                    'name' => "CURTV {$plan['label']} monthly", 'subscription_plan_id' => $object['id'],
                    'phases' => [['cadence' => 'MONTHLY', 'ordinal' => 0, 'pricing' => ['type' => 'STATIC', 'price_money' => ['amount' => $plan['price_usd'] * 100, 'currency' => 'USD']]]],
                ]],
            ])['catalog_object'];
            Db::run('INSERT INTO square_plans (environment, plan, plan_id, variation_id, price_usd) VALUES (?, ?, ?, ?, ?)',
                [$env, $key, $object['id'], $variation['id'], $plan['price_usd']]);
            $made[$key] = $variation['id'];
        }
        return $made;
    }

    private static function variation(string $plan): string
    {
        $price = self::plans(self::kindOf($plan))[$plan]['price_usd'] ?? 0;
        $row = $price > 0 ? Db::one('SELECT variation_id FROM square_plans WHERE environment = ? AND plan = ? AND price_usd = ?', [SquareClient::environment(), $plan, $price]) : null;
        if ($row === null) {
            throw new ApiError($price > 0 ? 'That plan is not set up for payment yet.' : 'Choose a paid plan.', $price > 0 ? 503 : 400);
        }
        return $row['variation_id'];
    }

    /** A Square-hosted checkout page. Card details never touch this server. */
    public static function checkout(array $user, array $body): array
    {
        $org = Orgs::authorize($user, $body['org_id'] ?? null, 'billing.manage');
        $plan = is_string($body['plan'] ?? null) ? $body['plan'] : '';
        $variation = self::variation($plan);
        $kind = self::kindOf($plan);
        $b = self::row((int) $org['id'], $kind);
        $pausedPastPaid = $b['subscription_status'] === 'PAUSED' && ($b['charged_through'] === null || $b['charged_through'] < gmdate('Y-m-d'));
        if (in_array($b['subscription_status'], ['ACTIVE', 'PENDING', 'PAUSED'], true) && $b['cancel_date'] === null && !$pausedPastPaid) {
            throw new ApiError('You already have a subscription; change its plan instead.', 409);
        }
        RateLimit::hit('checkout:' . $org['id'], 20, 3600);
        $label = self::plans($kind)[$plan]['label'] . ($kind === 'storage' ? ' storage' : '');
        $link = SquareClient::call('POST', '/v2/online-checkout/payment-links', [
            'idempotency_key' => bin2hex(random_bytes(16)),
            'order' => [
                'location_id' => Config::require('CRVIDEO_SQUARE_LOCATION_ID'),
                'reference_id' => $org['public_id'],
                'line_items' => [['name' => "CURTV $label", 'quantity' => '1', 'base_price_money' => ['amount' => self::plans($kind)[$plan]['price_usd'] * 100, 'currency' => 'USD']]],
            ],
            'checkout_options' => ['subscription_plan_id' => $variation, 'redirect_url' => rtrim(Config::require('CRVIDEO_BASE_URL'), '/') . '/account/#billing'],
        ])['payment_link'];
        Db::run('INSERT INTO billing_checkouts (order_id, org_id, plan, created_at) VALUES (?, ?, ?, ?)', [$link['order_id'], $org['id'], $plan, time()]);
        Audit::log('billing.checkout', (int) $user['id'], (int) $org['id'], $plan);
        return ['url' => $link['url']];
    }

    private static function subscription(array $user, mixed $orgId, string $kind): array
    {
        $org = Orgs::authorize($user, $orgId, 'billing.manage');
        $b = self::row((int) $org['id'], $kind);
        if ($b['subscription_id'] === null || !in_array($b['subscription_status'], ['ACTIVE', 'PENDING'], true)) {
            throw new ApiError('There is no active subscription.', 409);
        }
        return [$org, $b];
    }

    public static function cancel(array $user, array $body): void
    {
        $kind = self::kind($body['kind'] ?? null);
        [$org, $b] = self::subscription($user, $body['org_id'] ?? null, $kind);
        SquareClient::call('POST', '/v2/subscriptions/' . rawurlencode($b['subscription_id']) . '/cancel', []);
        Audit::log('billing.cancel', (int) $user['id'], (int) $org['id'], $b['subscription_id']);
        self::sync((int) $org['id']);
    }

    /** Upgrade or downgrade; Square applies it at the next billing date. */
    public static function changePlan(array $user, array $body): void
    {
        $plan = is_string($body['plan'] ?? null) ? $body['plan'] : '';
        [$org, $b] = self::subscription($user, $body['org_id'] ?? null, self::kindOf($plan));
        $variation = self::variation($plan);
        SquareClient::call('POST', '/v2/subscriptions/' . rawurlencode($b['subscription_id']) . '/swap-plan', ['new_plan_variation_id' => $variation]);
        Audit::log('billing.change_plan', (int) $user['id'], (int) $org['id'], $plan);
        self::sync((int) $org['id']);
    }

    /** The Square customer who paid one of this organization's checkouts. */
    private static function payer(int $orgId): ?string
    {
        foreach (Db::all('SELECT order_id FROM billing_checkouts WHERE org_id = ? ORDER BY created_at DESC LIMIT 5', [$orgId]) as $checkout) {
            $order = SquareClient::call('GET', '/v2/orders/' . rawurlencode($checkout['order_id']))['order'] ?? [];
            foreach ($order['tenders'] ?? [] as $tender) {
                $customer = $tender['customer_id'] ?? null;
                if ($customer === null && isset($tender['payment_id'])) {
                    $customer = SquareClient::call('GET', '/v2/payments/' . rawurlencode($tender['payment_id']))['payment']['customer_id'] ?? null;
                }
                if ($customer !== null) {
                    return $customer;
                }
            }
        }
        return null;
    }

    /** Fallback when the checkout order does not name the payer: a Square customer
     *  with an owner's verified email who holds a subscription. */
    private static function payerByEmail(int $orgId): ?string
    {
        $owners = Db::all(
            "SELECT u.email FROM memberships m JOIN users u ON u.id = m.user_id WHERE m.org_id = ? AND m.role = 'owner' AND u.email_verified_at IS NOT NULL LIMIT 3",
            [$orgId],
        );
        foreach ($owners as $owner) {
            $customers = SquareClient::call('POST', '/v2/customers/search', ['query' => ['filter' => ['email_address' => ['exact' => $owner['email']]]]])['customers'] ?? [];
            foreach (array_slice($customers, 0, 5) as $customer) {
                $subs = SquareClient::call('POST', '/v2/subscriptions/search', ['query' => ['filter' => ['customer_ids' => [$customer['id']]]]])['subscriptions'] ?? [];
                if (array_filter($subs, static fn (array $s) => in_array($s['status'], ['ACTIVE', 'PENDING'], true))) {
                    return $customer['id'];
                }
            }
        }
        return null;
    }

    /** Reads the organization's current subscriptions from Square and applies them.
     *  Returns the broadcasting plan. */
    public static function sync(int $orgId): string
    {
        self::syncKind($orgId, 'storage');
        return self::syncKind($orgId, 'plan');
    }

    private static function syncKind(int $orgId, string $kind): string
    {
        $b = self::row($orgId, $kind);
        $like = $kind === 'storage' ? 'LIKE' : 'NOT LIKE';
        $newest = Db::one("SELECT MAX(created_at) AS t FROM billing_checkouts WHERE org_id = ? AND plan $like 'storage\\_%'", [$orgId])['t'];
        $live = in_array($b['subscription_status'], ['ACTIVE', 'PENDING'], true);
        // A newer checkout may have been paid by a different Square customer.
        $customer = (!$live && $newest !== null ? self::payer($orgId) ?? self::payerByEmail($orgId) : null) ?? $b['customer_id'];
        if ($customer === null) {
            return self::refreshPlan($orgId, $kind);
        }
        $found = SquareClient::call('POST', '/v2/subscriptions/search', ['query' => ['filter' => ['customer_ids' => [$customer]]]])['subscriptions'] ?? [];
        $ours = [];
        foreach (Db::all('SELECT variation_id, plan FROM square_plans WHERE environment = ?', [SquareClient::environment()]) as $p) {
            if (self::kindOf($p['plan']) === $kind) {
                $ours[$p['variation_id']] = $p['plan'];
            }
        }
        $checkedOut = array_column(Db::all('SELECT DISTINCT plan FROM billing_checkouts WHERE org_id = ?', [$orgId]), 'plan');
        $rank = ['ACTIVE' => 0, 'PENDING' => 1, 'PAUSED' => 2, 'DEACTIVATED' => 3, 'CANCELED' => 4, 'COMPLETED' => 5];
        $candidates = array_filter($found, static function (array $s) use ($ours, $checkedOut, $b, $orgId): bool {
            if (!isset($ours[$s['plan_variation_id'] ?? ''])) {
                return false;
            }
            // Two organizations can share one payer: never take another's subscription.
            if (Db::one('SELECT 1 FROM org_billing WHERE subscription_id = ? AND org_id <> ?', [$s['id'], $orgId])) {
                return false;
            }
            return $s['id'] === $b['subscription_id'] || in_array($ours[$s['plan_variation_id']], $checkedOut, true);
        });
        usort($candidates, static fn (array $x, array $y) => [$rank[$x['status']] ?? 9, $y['created_at'] ?? ''] <=> [$rank[$y['status']] ?? 9, $x['created_at'] ?? '']);
        $s = $candidates[0] ?? null;
        if ($s === null) {
            Db::run('UPDATE org_billing SET customer_id = ?, synced_at = ? WHERE org_id = ? AND kind = ?', [$customer, time(), $orgId, $kind]);
            return self::refreshPlan($orgId, $kind);
        }
        $pastDue = $s['status'] === 'DEACTIVATED';
        $invoiceId = $s['invoice_ids'][0] ?? null;
        if (!$pastDue && $invoiceId !== null) {
            $invoice = SquareClient::call('GET', '/v2/invoices/' . rawurlencode($invoiceId))['invoice'] ?? [];
            $due = $invoice['payment_requests'][0]['due_date'] ?? null;
            $pastDue = ($invoice['status'] ?? null) === 'UNPAID' && ($due === null || $due <= gmdate('Y-m-d'));
        }
        Db::run(
            'UPDATE org_billing SET customer_id = ?, subscription_id = ?, subscription_status = ?, subscribed_plan = ?, charged_through = ?, cancel_date = ?,
                    past_due_since = IF(?, COALESCE(past_due_since, ?), NULL), synced_at = ? WHERE org_id = ? AND kind = ?',
            [$customer, $s['id'], $s['status'], $ours[$s['plan_variation_id']], $s['charged_through_date'] ?? null, $s['canceled_date'] ?? null,
                $pastDue ? 1 : 0, time(), time(), $orgId, $kind],
        );
        return self::refreshPlan($orgId, $kind);
    }

    public static function verifySignature(string $body, string $signature): bool
    {
        $key = (string) Config::get('CRVIDEO_SQUARE_WEBHOOK_SIGNATURE_KEY');
        $url = (string) (Config::get('CRVIDEO_SQUARE_WEBHOOK_URL') ?: rtrim((string) Config::get('CRVIDEO_BASE_URL'), '/') . '/api/square-webhook.php');
        return $key !== '' && $signature !== '' && hash_equals(base64_encode(hash_hmac('sha256', $url . $body, $key, true)), $signature);
    }

    /** A verified event. Each event id is processed once. */
    public static function handleEvent(array $event): string
    {
        $id = $event['event_id'] ?? null;
        $type = (string) ($event['type'] ?? '');
        if (!is_string($id) || $id === '' || strlen($id) > 100) {
            throw new ApiError('Not a Square event.');
        }
        if (preg_match('/^(subscription|invoice|payment)\./', $type) !== 1) {
            return 'ignored';
        }
        if (Db::run('INSERT IGNORE INTO webhook_events (event_id, type, received_at) VALUES (?, ?, ?)', [$id, substr($type, 0, 60), time()])->rowCount() !== 1) {
            return 'duplicate';
        }
        try {
            $o = $event['data']['object'] ?? [];
            $sub = $o['subscription']['id'] ?? $o['invoice']['subscription_id'] ?? null;
            $customer = $o['subscription']['customer_id'] ?? $o['invoice']['primary_recipient']['customer_id'] ?? $o['payment']['customer_id'] ?? null;
            $orderId = $o['payment']['order_id'] ?? $o['invoice']['order_id'] ?? null;
            $orgs = array_column(Db::all(
                'SELECT org_id FROM org_billing WHERE subscription_id = ? OR customer_id = ? UNION SELECT org_id FROM billing_checkouts WHERE order_id = ?',
                [$sub, $customer, $orderId],
            ), 'org_id');
            if ($orgs === [] && $customer !== null) {
                // subscription.created can arrive before the payment event: resolve a bounded batch of recent checkouts.
                foreach (Db::all('SELECT DISTINCT org_id FROM billing_checkouts WHERE created_at > ? ORDER BY org_id DESC LIMIT 5', [time() - 86400]) as $row) {
                    if (self::payer((int) $row['org_id']) === $customer) {
                        $orgs[] = $row['org_id'];
                    }
                }
            }
            foreach (array_unique($orgs) as $orgId) {
                self::sync((int) $orgId);
            }
            return $orgs === [] ? 'unmatched' : 'processed';
        } catch (Throwable $e) {
            Db::run('DELETE FROM webhook_events WHERE event_id = ?', [$id]); // let Square retry
            throw $e;
        }
    }

    /** Cron: catch missed webhooks and expire grace periods and overrides. */
    public static function reconcile(): int
    {
        $n = 0;
        if (SquareClient::configured()) {
            $stale = Db::all(
                'SELECT DISTINCT o.id FROM organizations o LEFT JOIN org_billing b ON b.org_id = o.id LEFT JOIN billing_checkouts c ON c.org_id = o.id
                 WHERE (b.subscription_id IS NOT NULL OR c.created_at > ?) AND COALESCE(b.synced_at, 0) < ? LIMIT 10',
                [time() - 7 * 86400, time() - 3600],
            );
            foreach ($stale as $row) {
                $orgId = (int) $row['id'];
                self::row($orgId, 'plan');
                self::row($orgId, 'storage');
                Db::run('UPDATE org_billing SET synced_at = ? WHERE org_id = ?', [time(), $orgId]);
                self::sync($orgId);
                $n++;
            }
        }
        foreach (Db::all("SELECT org_id, kind FROM org_billing WHERE past_due_since IS NOT NULL OR override_until IS NOT NULL OR subscription_status <> 'ACTIVE'") as $row) {
            self::refreshPlan((int) $row['org_id'], $row['kind']);
        }
        Db::run('DELETE FROM webhook_events WHERE received_at < ?', [time() - 90 * 86400]);
        return $n;
    }
}
