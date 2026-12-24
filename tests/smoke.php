<?php
define('ABSPATH', __DIR__);
function add_action(...$ignored) {}
function wp_parse_url($url) { return parse_url($url); }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function sanitize_textarea_field($value) { return trim(strip_tags($value)); }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function wc_get_price_decimals() { return $GLOBALS['wc_price_decimals'] ?? 2; }
function get_woocommerce_currency() { return $GLOBALS['store_currency'] ?? 'EUR'; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function add_option($key, $value, $deprecated, $autoload) { $GLOBALS['options'][$key] = $value; }
function wc_format_decimal($value, $decimals = false, $trim_zeros = false) {
    $formatted = $decimals === false ? (string) $value : number_format((float) $value, $decimals, '.', '');
    return $trim_zeros && strpos($formatted, '.') !== false ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
}
function WC() {
    return (object) ['countries' => new class {
        public function get_countries() { return ['IR' => 'Iran', 'DE' => 'Germany']; }
    }];
}
class WC_Order {
    private $data;
    public function __construct(array $data) { $this->data = $data; }
    public function get_total() { return $this->data['total']; }
    public function get_meta($key) { return $this->data[$key] ?? ''; }
}
require __DIR__ . '/../paymay-server/paymay-server.php';
require __DIR__ . '/../paymay-server/orders.php';

function check($condition, string $test) {
    if (!$condition) {
        throw new RuntimeException($test);
    }
    echo "PASS: $test\n";
}
check(paymay_price(1290, 2) === '12.90' && paymay_price(1000, 0) === '1000', 'EUR cents and whole IRR/IRT units');
check(paymay_client_origin('https://salso.design/?test=1') === 'https://salso.design', 'Valid HTTPS return URL');
foreach (['http://salso.design', 'https://salso.design@other.example', 'https://salso.design/#bad',
    "https://salso.design/\r\nexample", 'https://salso.design\\@other.example/'] as $candidate) {
    check(paymay_client_origin($candidate) === '', 'Reject unsafe return URL');
}
check(paymay_client_origin('https://salso.design.other.example') !== 'https://salso.design', 'Host is matched exactly');
check(paymay_total_matches(new WC_Order(['total' => '12.90', '_paymay_amount' => 1290, '_paymay_currency' => 'EUR'])), 'Exact checkout total');
check(!paymay_total_matches(new WC_Order(['total' => '1.29', '_paymay_amount' => 1290, '_paymay_currency' => 'EUR'])), 'Reject changed checkout total');
check(paymay_total_matches(new WC_Order(['total' => '1.23400000', '_paymay_amount' => 1234, '_paymay_currency' => 'BHD', '_paymay_scale' => '3'])),
    'A saved three-decimal amount ignores trailing zeros and the current WooCommerce precision');
check(!paymay_total_matches(new WC_Order(['total' => '1.23401', '_paymay_amount' => 1234, '_paymay_currency' => 'BHD', '_paymay_scale' => '3'])),
    'Do not round a changed total into a valid payment amount');
check(paymay_total_matches(new WC_Order(['total' => '150000.00', '_paymay_amount' => 150000, '_paymay_currency' => 'IRT'])),
    'Legacy whole-toman orders retain their recorded amount');
check(paymay_total_matches(new WC_Order(['total' => '10.05', '_paymay_amount' => 1005, '_paymay_currency' => 'TOKN', '_paymay_scale' => '2'])),
    'A custom currency uses the stored scale');
$store_currency = 'TOKN';
$wc_price_decimals = 3;
paymay_initialize_amount_scale();
check(paymay_store_scale() === 3, 'A new center follows WooCommerce precision regardless of currency');
$store_currency = 'JPY';
$options['paymay_amount_scale'] = '0';
check(paymay_store_scale() === 0, 'Any center can use explicit whole units');
$options = ['paymay_clients' => ['existing' => ['enabled' => true]]];
$store_currency = 'IRT';
paymay_initialize_amount_scale();
check(paymay_store_scale() === 0, 'An upgraded toman center retains its existing API units');
$options['paymay_amount_scale'] = '4';
check(paymay_store_scale() === null, 'A scale WooCommerce cannot store fails closed');
check(paymay_nonnegative_int(12345678901), 'The center accepts amounts above the previous gateway-specific cap');
$base = ['billing' => ['email' => 'sample@example.com', 'phone' => '09000000000', 'country' => 'ir'],
    'shipping' => ['phone' => '09000000001'], 'items' => [['name' => 'Print', 'quantity' => 2]],
    'totals' => ['subtotal' => 1200, 'discount' => 100, 'shipping' => 0, 'fees' => 0, 'tax' => 190],
    'metadata' => ['kiosk_id' => '01']];
$order = paymay_details($base, 1290);
check($order['billing']['country'] === 'IR' && $order['shipping']['phone'] === '09000000001'
    && $order['items'][0]['quantity'] === 2, 'Preserve address, phone, and item details');
try {
    paymay_details($base, 1289);
    throw new RuntimeException('Unexpectedly accepted a mismatched breakdown');
} catch (InvalidArgumentException $expected) {
    check(true, 'Reject mismatched detailed amounts');
}
