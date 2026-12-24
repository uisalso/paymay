<?php

define('ABSPATH', __DIR__);

function add_action(...$ignored) {}
function wp_parse_url($url) { return parse_url($url); }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($value)); }
function get_option($key, $default) { return $GLOBALS['options'][$key] ?? $default; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function wc_get_checkout_url() { return 'https://center.example/checkout/'; }
function nocache_headers() {}
function __($message, $domain) { return $message; }
function wc_add_notice($message, $type, $data = []) { $GLOBALS['notice'] = [$message, $type, $data]; }
function wc_get_notices() { return $GLOBALS['notices'] ?? []; }
function wc_set_notices($notices) { $GLOBALS['notices'] = $notices; }
function apply_filters($hook, $value, ...$args) { return $value; }
function add_filter($hook, $callback, $priority) { $GLOBALS['filters'][$hook] = $callback; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }

class WC_Order
{
    public $meta;
    public $needs_payment = true;

    public function __construct(array $meta) { $this->meta = $meta; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save_meta_data() {}
    public function get_order_key() { return 'wc_order_test'; }
    public function get_id() { return 42; }
    public function get_payment_method() { return 'WC_Gateway_Zibal'; }
    public function needs_payment() { return $this->needs_payment; }
    public function is_paid() { return !$this->needs_payment; }
    public function get_checkout_payment_url() { return 'https://shop.example/checkout/order-pay/23/'; }
    public function get_checkout_order_received_url() { return 'https://shop.example/checkout/order-received/23/'; }
}

class WC_Payment_Gateway
{
    public $result;
    public $order_id;

    public function process_payment($order_id)
    {
        $this->order_id = $order_id;
        return $this->result;
    }
}

require __DIR__ . '/../paymay-server/paymay-server.php';
require __DIR__ . '/../paymay-server/direct.php';
require __DIR__ . '/../paymay-server/zibal.php';
require __DIR__ . '/../paymay-client/checkout.php';

function check($condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
    echo "PASS: $test\n";
}

$id = 'pym_42_111111111111111111111111';
$options = ['paymay_clients' => ['client' => ['origin' => 'https://shop.example']]];
$order = new WC_Order([
    '_paymay_id' => $id,
    '_paymay_client' => 'client',
    '_paymay_return' => 'https://shop.example/return',
    '_zibal_track_id' => '1234',
    '_zibal_transactions' => [1234 => ['base_url' => 'https://gateway.zibal.ir', 'state' => 'requested']],
]);
$orders = [42 => $order];
check(paymay_zibal_active_url($order) === 'https://gateway.zibal.ir/start/1234', 'Reuse a gateway transaction across interruptions');

$_GET = ['key' => 'wrong'];
paymay_zibal_failed_return(42, '', 'payment_cancelled');
check(!isset($filters['wp_redirect']), 'Leave callbacks with invalid order keys untouched');

$_GET = ['key' => 'wc_order_test', 'trackId' => '1234'];
paymay_zibal_failed_return(42, '', 'zibal_connection_error');
$redirect = $filters['wp_redirect'];
check(strpos($redirect(wc_get_checkout_url()), 'paymay_return=pending') !== false, 'A verification connection failure stays pending');
check($redirect('https://center.example/other/') === 'https://center.example/other/', 'Only replace the gateway checkout redirect');
check(paymay_zibal_active_url($order) !== '', 'Do not create a replacement transaction while verification is uncertain');

paymay_zibal_failed_return(42, '', 'payment_cancelled');
$redirect = $filters['wp_redirect'];
check(strpos($redirect(wc_get_checkout_url()), 'paymay_return=failed') !== false, 'A cancelled payment returns to the client with failure');
paymay_zibal_failed_return(42, '', 202);
check(paymay_zibal_active_url($order) === '', 'An unpaid verdict permits a fresh gateway attempt');

$order->meta['_paymay_return'] = 'https://other.example/return';
check(paymay_return_url($order, 'failed') === '', 'Reject a return to a different origin');
$order->meta['_paymay_client_payment'] = ['id' => $id];
$_GET = ['paymay_id' => $id, 'paymay_return' => 'failed'];
check(paymay_client_return_destination($order) === $order->get_checkout_payment_url()
    && $notice[1] === 'error', 'Show an unsuccessful payment with a retry on the source order');
$_GET['paymay_id'] = 'unrelated';
check(paymay_client_return_destination($order) === '', 'An unrelated return signal leaves the user on the confirmation check');
$_GET = ['paymay_id' => $id, 'paymay_return' => 'paid'];
check(paymay_client_return_destination($order) === '', 'A paid browser hint waits for backend confirmation before redirecting');
$notices = [
    'error' => [['notice' => 'An unrelated checkout message'], ['notice' => $notice[0], 'data' => $notice[2]]],
];
$order->needs_payment = false;
check(paymay_client_return_destination($order) === $order->get_checkout_order_received_url(), 'A settled order shows the order confirmation');
check($notices['error'] === [['notice' => 'An unrelated checkout message']], 'Clear stale Paymay notices and retain other notices');
check(paymay_client_paid_retry_destination($order, $order->get_order_key()) === $order->get_checkout_order_received_url(),
    'An already-paid order bypasses the stale retry page');
check(paymay_client_paid_retry_destination($order, 'wrong') === '', 'A stale retry cannot redirect without the order key');

$gateway = new WC_Payment_Gateway();
$gateway->result = ['result' => 'success', 'redirect' => 'https://provider.example/pay/42#session'];
check(paymay_process_direct_gateway($order, $gateway) === $gateway->result['redirect'] && $gateway->order_id === 42,
    'A non-Zibal gateway uses the regular WooCommerce payment redirect');
$gateway->result = ['result' => 'success', 'redirect' => 'https://center.example/checkout/order-pay/42/?key=example'];
check(paymay_process_direct_gateway($order, $gateway) === $gateway->result['redirect'], 'Preserve a gateway-requested WooCommerce receipt step');
$gateway->result = ['result' => 'success', 'redirect' => 'http://provider.example/pay/42'];
check(paymay_process_direct_gateway($order, $gateway) === '', 'Reject a non-HTTPS payment destination');
$gateway->result = ['result' => 'failure', 'redirect' => 'https://provider.example/pay/42'];
check(paymay_process_direct_gateway($order, $gateway) === '', 'Reject a redirect from an unsuccessful gateway start');
