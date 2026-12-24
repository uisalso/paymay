<?php
require __DIR__ . '/smoke.php';

$stored_orders = [];
function wc_get_order_id_by_order_key($key)
{
    global $stored_orders;
    foreach ($stored_orders as $id => $entry) {
        if ($entry['key'] === $key) {
            return $id;
        }
    }
    return 0;
}
function wc_get_order($id)
{
    global $stored_orders;
    return isset($stored_orders[$id]) ? new WC_Order($stored_orders[$id]['meta']) : false;
}

$digest = hash('sha256', 'first-payment');
$key = paymay_wc_order_key($digest);
check(strlen($key) === 22 && $key === substr($key, 0, 22), 'Key survives WooCommerce setter without truncation');
check($key !== paymay_wc_order_key(hash('sha256', 'second-payment')), 'Different requests have different native keys');
$legacy = substr('wc_order_paymay_' . $digest, 0, 22);
$metadata = ['_paymay_client' => 'pilot-a', '_paymay_external_id' => 'checkout-01'];
$stored_orders = [101 => ['key' => $legacy, 'meta' => $metadata]];
check(paymay_find_payment_order($key, $digest, 'pilot-a', 'checkout-01') instanceof WC_Order, 'Resolve the exact legacy order');
check(paymay_find_payment_order($key, $digest, 'pilot-b', 'checkout-01') === null, 'Legacy prefix match cannot cross clients');
$stored_orders = [101 => ['key' => $key, 'meta' => $metadata]];
check(paymay_find_payment_order($key, $digest, 'pilot-a', 'checkout-01') instanceof WC_Order, 'Resolve repeated modern order reference');
try {
    paymay_find_payment_order($key, $digest, 'pilot-a', 'checkout-02');
    throw new Exception('Expected a mismatched native order key rejection');
} catch (RuntimeException $expected) {
    check(true, 'Fail closed on an unexpected order key match');
}
