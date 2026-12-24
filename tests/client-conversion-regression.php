<?php
define('ABSPATH', __DIR__);
function untrailingslashit($x) { return rtrim($x, '/'); }
function wp_parse_url($x) { return parse_url($x); }
function wp_salt($x) { return 'local-test-only'; }
function home_url($path) { return 'https://salso.design' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function get_option($name, $default) { return $GLOBALS['settings'][$name] ?? $default; }
class WC_Order {
    function get_id() { return 81; }
    function get_order_number() { return 'SO-81'; }
    function get_order_key() { return 'woocommerce-example'; }
    function get_address($type) { return $type === 'billing' ? ['first_name' => 'Sara', 'phone' => '09000000000'] : ['first_name' => 'Ali', 'address_1' => 'Sample 2']; }
    function get_total() { return '11.00'; }
    function get_total_tax() { return '1.00'; }
    function get_currency() { return 'EUR'; }
    function get_coupon_codes() { return ['PILOT']; }
    function get_shipping_method() { return 'Test delivery'; }
    function get_customer_note() { return 'Call before delivery.'; }
    function get_discount_total() { return '2.00'; }
    function get_shipping_total() { return '3.00'; }
    function get_fees() { return []; }
    function get_items($type) {
        return [new class {
            function get_quantity() { return 2; }
            function get_name() { return 'Test photo'; }
            function get_subtotal() { return '9.00'; }
            function get_total() { return '7.00'; }
            function get_total_tax() { return '1.00'; }
            function get_product_id() { return 42; }
            function get_variation_id() { return 0; }
            function get_product() { return false; }
        }];
    }
}
require __DIR__ . '/../paymay-client/checkout.php';
function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}
check(paymay_client_normalize_base('https://pay.example.com/wp-json/paymay/v1') === 'https://pay.example.com/wp-json/paymay/v1', 'Accept configured Paymay REST base');
check(paymay_client_normalize_base('http://salso.cc/wp-json/paymay/v1') === '', 'Reject non-HTTPS centers');
check(paymay_client_multiplier('0') === '' && paymay_client_multiplier('-1') === '', 'Reject non-positive conversion rates');
check(paymay_client_convert('12.50', '100000', 0) === 1250000, 'Multiply the major-unit WooCommerce total directly');
check(paymay_client_convert('0.005', '1', 2) === 1, 'Round half-up in destination minor units');
check(paymay_client_convert('12.50', '2300.5', 0) === 28756, 'Fractional rate with whole-toman settlement');
check(paymay_client_convert('1100.00', '1', 0) === 1100, 'Default one retains the same major amount');
check(paymay_client_convert('0.001', '0.01', 0) === 0, 'Small converted values safely normalize to zero');
$settings = ['woocommerce_paymay_settings' => [
    'api_base' => 'https://pay.example.com/wp-json/paymay/v1',
    'api_key' => 'pmk_' . str_repeat('a',12) . '_' . str_repeat('a',48),
]];
check(paymay_client_settings()['multiplier'] === '1', 'Default multiplier is one');
$order = new WC_Order();
$payment = paymay_client_payload($order, ['currency' => 'IRT', 'scale' => 0, 'multiplier' => '100000']);
check($payment['amount'] === 1100000 && $payment['currency'] === 'IRT', 'Convert order into center currency');
check($payment['scale'] === 0, 'Send the scale alongside the final amount');
$custom_currency = paymay_client_payload($order, ['currency' => 'TOKN', 'scale' => 8, 'multiplier' => '45']);
check($custom_currency['amount'] === 49500000000 && $custom_currency['currency'] === 'TOKN' && $custom_currency['scale'] === 8,
    'Support a custom currency and amounts supplied at up to eight decimal places');
check($payment['order']['metadata']['source_currency'] === 'EUR' && $payment['order']['metadata']['source_total'] === '11', 'Preserve the original WooCommerce total');
check($payment['order']['billing']['phone'] === '09000000000' && $payment['order']['shipping']['first_name'] === 'Ali', 'Forward billing and separate shipping');
check($payment['order']['items'][0]['quantity'] === 2 && $payment['order']['items'][0]['line_total'] === 700000
    && $payment['order']['items'][0]['line_tax'] === 100000 && $payment['order']['items'][0]['source_line_total'] === '7',
    'Forward converted and original line amounts for all order items');
check($payment['order']['totals'] === ['subtotal'=>900000,'discount'=>200000,'shipping'=>300000,'fees'=>0,'tax'=>100000], 'Map reconciled tax, shipping and discount');
check(strpos($payment['return_url'], 'return_proof=') !== false && strpos($payment['return_url'], 'woocommerce-example') === false, 'Use signed return URL without the native WooCommerce order key');
