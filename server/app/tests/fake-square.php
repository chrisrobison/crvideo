<?php
// Test double for the Square endpoints CURTV calls. State lives in a JSON file
// that tests edit to simulate payments. It is not evidence about real Square.
declare(strict_types=1);

$file = getenv('FAKE_SQUARE_STATE');
$s = json_decode((string) @file_get_contents($file), true) ?: ['n' => 0, 'orders' => [], 'subscriptions' => [], 'invoices' => [], 'payments' => []];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?? [];
$reply = static function (array $data, int $status = 200) use (&$s, $file): void {
    file_put_contents($file, json_encode($s));
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-token') {
    $reply(['errors' => [['code' => 'UNAUTHORIZED']]], 401);
}
$id = static function (string $prefix) use (&$s): string {
    return $prefix . (++$s['n']);
};
if ($path === '/v2/catalog/object') {
    $reply(['catalog_object' => ['id' => $id('CAT')] + $body['object']]);
}
if ($path === '/v2/online-checkout/payment-links') {
    $order = $id('ORDER');
    $s['orders'][$order] = ['id' => $order, 'reference_id' => $body['order']['reference_id'], 'tenders' => [], 'variation' => $body['checkout_options']['subscription_plan_id']];
    $reply(['payment_link' => ['url' => "https://square.test/pay/$order", 'order_id' => $order]]);
}
if (preg_match('#^/v2/orders/(\w+)$#', $path, $m)) {
    $reply(['order' => $s['orders'][$m[1]] ?? []]);
}
if (preg_match('#^/v2/payments/(\w+)$#', $path, $m)) {
    $reply(['payment' => $s['payments'][$m[1]] ?? []]);
}
if (preg_match('#^/v2/invoices/(\w+)$#', $path, $m)) {
    $reply(['invoice' => $s['invoices'][$m[1]] ?? []]);
}
if ($path === '/v2/customers/search') {
    $email = $body['query']['filter']['email_address']['exact'] ?? '';
    $reply(['customers' => array_values(array_filter($s['customers'] ?? [], static fn ($c) => $c['email_address'] === $email))]);
}
if ($path === '/v2/subscriptions/search') {
    $wanted = $body['query']['filter']['customer_ids'] ?? [];
    $reply(['subscriptions' => array_values(array_filter($s['subscriptions'], static fn ($x) => in_array($x['customer_id'], $wanted, true)))]);
}
if (preg_match('#^/v2/subscriptions/(\w+)/(cancel|swap-plan)$#', $path, $m) && isset($s['subscriptions'][$m[1]])) {
    if ($m[2] === 'cancel') {
        $s['subscriptions'][$m[1]]['canceled_date'] = $s['subscriptions'][$m[1]]['charged_through_date'];
    } else {
        $s['subscriptions'][$m[1]]['plan_variation_id'] = $body['new_plan_variation_id'];
    }
    $reply(['subscription' => $s['subscriptions'][$m[1]]]);
}
$reply(['errors' => [['code' => 'NOT_FOUND']]], 404);
