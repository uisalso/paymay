<?php
define('ABSPATH', __DIR__);
function add_filter(...$unused) {}
function add_action(...$unused) {}
function untrailingslashit($x) { return rtrim($x, '/'); }
function wp_parse_url($x) { return parse_url($x); }
function get_option($name, $default) { return $GLOBALS['settings'][$name] ?? $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['settings'][$name] = $value; }
function delete_option($name) { unset($GLOBALS['settings'][$name]); }
require __DIR__ . '/../paymay-client/checkout.php';
require __DIR__ . '/../paymay-client/paymay-client.php';
$key = 'pmk_' . str_repeat('a',12) . '_' . str_repeat('a',48);
foreach ([null, 'yes', 'no'] as $pilot) {
    $settings = [
        'woocommerce_paymay_settings' => ['enabled' => 'yes', 'currency' => 'IRT'],
        'paymay_test_settings' => ['api_key' => $key],
    ];
    if ($pilot !== null) {
        $settings['woocommerce_paymay_settings']['pilot'] = $pilot;
    }
    paymay_client_migrate_settings();
    $migrated = $settings['woocommerce_paymay_settings'];
    if ($migrated['enabled'] !== ($pilot === 'no' ? 'yes' : 'no')
        || $migrated['api_key'] !== $key || $migrated['api_base'] !== 'https://salso.cc/wp-json/paymay/v1'
        || $migrated['conversion_multiplier'] !== '1'
        || isset($migrated['currency']) || isset($migrated['pilot']) || isset($settings['paymay_test_settings'])) {
        throw new RuntimeException('Unexpected unified Paymay settings.');
    }
    echo 'PASS: preserve checkout exposure when the old pilot value is ' . var_export($pilot, true) . "\n";
}
$settings = [];
paymay_client_migrate_settings();
if (isset($settings['woocommerce_paymay_settings']) || paymay_client_settings() !== []) {
    throw new RuntimeException('Fresh installations must not use a pilot payment center.');
}
echo "PASS: a new install starts with no payment center\n";
