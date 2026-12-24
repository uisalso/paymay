<?php
/**
 * Plugin Name: Paymay Client
 * Description: Connect WooCommerce checkout to a Paymay payment center.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Salso Design
 * Author URI: https://salso.design/
 * Plugin URI: https://github.com/uisalso/paymay
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: paymay-client
 */

defined('ABSPATH') || exit;

add_filter('woocommerce_currencies', static function (array $currencies): array {
    $currencies['IRT'] = $currencies['IRT'] ?? 'Iranian toman';
    return $currencies;
});
add_filter('woocommerce_currency_symbol', static function ($symbol, $currency) {
    return $currency === 'IRT' && ($symbol === '' || $symbol === 'IRT') ? 'تومان' : $symbol;
}, 10, 2);

add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});
add_action('plugins_loaded', static function () {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }
    require_once __DIR__ . '/checkout.php';
    require_once __DIR__ . '/gateway.php';
    paymay_client_migrate_settings();
    add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
        $gateways[] = Paymay_Client_Gateway::class;
        return $gateways;
    });
    add_action('template_redirect', 'paymay_client_return', 1);
    add_action('template_redirect', 'paymay_client_redirect_paid_order', 2);
    add_action('paymay_client_poll', 'paymay_client_poll', 10, 2);
    add_action('rest_api_init', static function () {
        foreach (['paymay/v1', 'paymay-test/v1'] as $namespace) {
            register_rest_route($namespace, '/webhook', [
                'methods' => 'POST',
                'permission_callback' => 'paymay_client_webhook_permission',
                'callback' => 'paymay_client_webhook',
            ]);
        }
    });
}, 20);

add_action('woocommerce_blocks_loaded', static function () {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) {
        return;
    }
    require_once __DIR__ . '/blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry) {
        $registry->register(new Paymay_Client_Blocks());
    });
});

function paymay_client_migrate_settings(): void
{
    $version = (int) get_option('paymay_client_settings_version', 0);
    if ($version >= 4) {
        return;
    }
    $settings = (array) get_option('woocommerce_paymay_settings', []);
    // The pilot used this implicit URL. Migrate saved keys to their original destination.
    $pilot_base = 'https://salso.cc/wp-json/paymay/v1';
    if ($version < 3) {
        $legacy = (array) get_option('paymay_test_settings', []);
        if ($settings || $legacy) {
            $base = paymay_client_normalize_base((string) ($settings['api_base'] ?? $pilot_base));
            if (empty($settings['api_key']) && !empty($legacy['api_key']) && $base === $pilot_base) {
                $settings['api_key'] = $legacy['api_key'];
            }
            if (empty($settings['webhook_secret']) && !empty($legacy['webhook_secret'])) {
                $settings['webhook_secret'] = $legacy['webhook_secret'];
            }
            if (($settings['pilot'] ?? 'yes') !== 'no') {
                $settings['enabled'] = 'no';
            }
            $settings['conversion_multiplier'] = $settings['conversion_multiplier'] ?? '1';
            unset($settings['pilot'], $settings['currency']);
        }
    }
    if (!isset($settings['api_base']) && !empty($settings['api_key'])) {
        $settings['api_base'] = $pilot_base;
    }
    if ($settings && get_option('woocommerce_paymay_settings', []) !== $settings) {
        update_option('woocommerce_paymay_settings', $settings, false);
        if (get_option('woocommerce_paymay_settings', []) !== $settings) {
            return;
        }
    }
    if ($version < 3) {
        delete_option('paymay_test_settings');
    }
    update_option('paymay_client_settings_version', 4, false);
}

function paymay_client_webhook_permission(WP_REST_Request $request)
{
    $settings = (array) get_option('woocommerce_paymay_settings', []);
    $secret = $settings['webhook_secret'] ?? '';
    $timestamp = (string) $request->get_header('paymay-timestamp');
    $signature = (string) $request->get_header('paymay-signature');
    $body = $request->get_body();
    if ($secret === '' || strlen($body) > 16000 || !preg_match('/^[0-9]{10}$/D', $timestamp)
        || abs(time() - (int) $timestamp) > 300
        || !hash_equals('v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret), $signature)) {
        return new WP_Error('paymay_invalid_signature', __('Invalid Paymay webhook signature.', 'paymay-client'), ['status' => 401]);
    }
    return true;
}

function paymay_client_webhook(WP_REST_Request $request): WP_REST_Response
{
    $event = $request->get_json_params();
    if (!is_array($event) || ($event['type'] ?? '') !== 'payment.paid'
        || !is_array($event['payment'] ?? null) || ($event['payment']['status'] ?? '') !== 'paid') {
        return new WP_REST_Response(['accepted' => false], 400);
    }
    paymay_client_reconcile_event($event['payment']);
    return new WP_REST_Response(['accepted' => true], 200);
}
