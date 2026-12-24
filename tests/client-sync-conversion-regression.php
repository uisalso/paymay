<?php
define('ABSPATH', __DIR__);
function untrailingslashit($x) { return rtrim($x, '/'); }
function wp_parse_url($x) { return parse_url($x); }
function get_option($name, $default) {
    return $name === 'woocommerce_paymay_settings' ? [
        'api_base' => 'https://pay.example.com/wp-json/paymay/v1',
        'api_key' => 'pmk_' . str_repeat('a',12) . '_' . str_repeat('a',48),
    ] : $default;
}
function wp_safe_remote_request($url, $args) { return ['code' => 200, 'body' => json_encode($GLOBALS['remote'])]; }
function is_wp_error($reply) { return false; }
function wp_remote_retrieve_response_code($reply) { return $reply['code']; }
function wp_remote_retrieve_body($reply) { return $reply['body']; }
function wc_get_logger() {
    return new class {
        function error($message, $context) { $GLOBALS['mismatch_logged'] = true; }
    };
}
$wpdb = new class {
    public $prefix = 'wp_';
    function prepare($sql, $value) { return $sql; }
    function get_var($sql) { return '1'; }
};
class WC_Order {
    private $id;
    function __construct($id) { $this->id = $id; }
    function get_id() { return $this->id; }
    function get_payment_method() { return 'paymay'; }
    function get_meta($key) { return $GLOBALS['meta'][$key] ?? ''; }
    function get_total() { return '11.00'; }
    function get_currency() { return 'EUR'; }
    function is_paid() { return $GLOBALS['state'] === 'paid'; }
    function has_status($status) { return $GLOBALS['state'] === $status; }
    function needs_payment() { return $GLOBALS['state'] === 'pending'; }
    function payment_complete($transaction_id) { $GLOBALS['state'] = 'paid'; $GLOBALS['completions']++; return true; }
    function add_order_note($note) { $GLOBALS['notes']++; }
    function update_meta_data($key, $value) { $GLOBALS['meta'][$key] = $value; }
    function save_meta_data() {}
}
require __DIR__ . '/../paymay-client/checkout.php';
function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}
$meta = ['_paymay_client_payment' => ['id' => 'pym_42_111111111111111111111111',
    'api_base' => 'https://pay.example.com/wp-json/paymay/v1', 'external_id' => 'wc-pilot-81', 'amount' => 1100, 'currency' => 'IRT', 'source_currency' => 'EUR', 'source_total' => '11']];
$remote = $meta['_paymay_client_payment'] + ['status' => 'pending'];
$state = 'pending';
$completions = 0;
$notes = 0;
check(!paymay_client_sync(81) && $completions === 0, 'Remote pending never completes the source order');
$remote['status'] = 'paid';
$remote['amount'] = 1;
check(paymay_client_sync(81) && $completions === 0 && $mismatch_logged, 'A verified amount mismatch blocks fulfilment');
$remote['amount'] = 1100;
check(paymay_client_sync(81) && $completions === 1, 'Matching server-side paid result completes the source order');
check(paymay_client_sync(81) && $completions === 1, 'Repeated reconciliation does not complete twice');
$state = 'cancelled';
check(paymay_client_sync(81) && $completions === 1 && $notes === 1, 'Late payment on a canceled order is flagged for review');
