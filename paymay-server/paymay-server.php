<?php
/**
 * Plugin Name: Paymay Server
 * Description: Receives external payment orders and uses the store's configured WooCommerce gateway.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Salso Design
 * Author URI: https://salso.design/
 * Plugin URI: https://github.com/uisalso/paymay
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: paymay-server
 */

defined('ABSPATH') || exit;

add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function () {
    if (!class_exists('WooCommerce')) {
        return;
    }
    require_once __DIR__ . '/orders.php';
    require_once __DIR__ . '/settings.php';
    require_once __DIR__ . '/direct.php';
    require_once __DIR__ . '/zibal.php';
    add_action('init', 'paymay_initialize_amount_scale');
    add_action('rest_api_init', 'paymay_register_routes');
    add_action('template_redirect', 'paymay_checkout_route', 1);
    add_filter('woocommerce_available_payment_gateways', 'paymay_limit_gateway');
    add_action('woocommerce_before_pay_action', 'paymay_validate_checkout');
    add_action('woocommerce_pay_order_before_submit', 'paymay_render_summary');
    add_action('woocommerce_receipt_WC_Gateway_Zibal', 'paymay_zibal_receipt_tls', 1);
    add_action('woocommerce_api_wc_gateway_zibal', 'paymay_zibal_callback_tls', 1);
    add_action('WC_Gateway_Zibal_Return_from_Gateway_Failed', 'paymay_zibal_failed_return', 10, 3);
    add_action('woocommerce_payment_complete', 'paymay_queue_webhook');
    add_action('woocommerce_order_payment_status_changed', 'paymay_queue_webhook');
    add_action('paymay_deliver_webhook', 'paymay_deliver_webhook', 10, 2);
    add_action('admin_menu', 'paymay_admin_menu');
});

function paymay_register_routes(): void
{
    register_rest_route('paymay/v1', '/configuration', [
        'methods' => 'GET',
        'permission_callback' => 'paymay_api_permission',
        'callback' => 'paymay_read_configuration',
    ]);
    register_rest_route('paymay/v1', '/payments', [
        'methods' => 'POST',
        'permission_callback' => 'paymay_api_permission',
        'callback' => 'paymay_create_payment',
    ]);
    register_rest_route('paymay/v1', '/payments/(?P<id>pym_[1-9][0-9]*_[a-f0-9]{24})', [
        'methods' => 'GET',
        'permission_callback' => 'paymay_api_permission',
        'callback' => 'paymay_read_payment',
    ]);
}

function paymay_read_configuration(WP_REST_Request $request)
{
    $client = paymay_api_client($request);
    $currency = get_woocommerce_currency();
    $scale = paymay_store_scale();
    if (!$client || !$client['enabled']) {
        return paymay_error('client_paused', 'This payment client is paused.', 403);
    }
    if ($scale === null || !isset(get_woocommerce_currencies()[$currency])) {
        return paymay_error('payment_unavailable', 'Check the store currency and Paymay decimal places.', 503);
    }
    return new WP_REST_Response(['currency' => $currency, 'scale' => $scale], 200, ['Cache-Control' => 'no-store']);
}

function paymay_error(string $code, string $message, int $status): WP_Error
{
    return new WP_Error($code, $message, ['status' => $status]);
}

function paymay_clients(): array
{
    $clients = get_option('paymay_clients', []);
    return is_array($clients) ? $clients : [];
}

function paymay_api_client(WP_REST_Request $request): ?array
{
    $authorization = (string) $request->get_header('authorization');
    if (!preg_match('/^Bearer (pmk_([a-f0-9]{12})_[a-f0-9]{48})$/D', $authorization, $matches)) {
        return null;
    }
    $client = paymay_clients()[$matches[2]] ?? null;
    if (!$client || !empty($client['deleted_at']) || !hash_equals($client['key_digest'], hash('sha256', $matches[1]))) {
        return null;
    }
    return $client;
}

function paymay_api_permission(WP_REST_Request $request)
{
    return paymay_api_client($request) !== null
        ? true
        : paymay_error('invalid_client_key', 'A valid Paymay client key is required.', 401);
}

function paymay_client_origin(string $url): string
{
    if (strlen($url) > 2048 || preg_match('/[\x00-\x20\\\\]/', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return '';
    }
    $parts = wp_parse_url($url);
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        return '';
    }
    $port = (int) ($parts['port'] ?? 443);
    return 'https://' . strtolower($parts['host']) . ($port === 443 ? '' : ':' . $port);
}

function paymay_legacy_scale(string $currency): ?int
{
    $scales = ['EUR' => 2, 'IRR' => 0, 'IRT' => 0];
    return $scales[$currency] ?? null;
}

function paymay_initialize_amount_scale(): void
{
    if (get_option('paymay_amount_scale') !== false) {
        return;
    }
    // Keep the published amount units for centers created before scale was configurable.
    $legacy = paymay_clients() ? paymay_legacy_scale(get_woocommerce_currency()) : null;
    $choice = $legacy === null ? 'woocommerce' : (string) $legacy;
    add_option('paymay_amount_scale', $choice, '', false);
}

function paymay_wc_scale(): int
{
    return max(0, min(8, wc_get_price_decimals()));
}

function paymay_parse_scale($value): ?int
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-8]$/D', (string) $value)) {
        return null;
    }
    return (int) $value;
}

function paymay_store_scale(): ?int
{
    $setting = get_option('paymay_amount_scale', 'woocommerce');
    if ($setting === 'woocommerce') {
        return paymay_wc_scale();
    }
    $scale = paymay_parse_scale($setting);
    return $scale !== null && $scale <= paymay_wc_scale() ? $scale : null;
}

function paymay_order_scale(WC_Order $order): ?int
{
    $stored = $order->get_meta('_paymay_scale');
    return $stored === '' ? paymay_legacy_scale((string) $order->get_meta('_paymay_currency')) : paymay_parse_scale($stored);
}

function paymay_price(int $amount, int $scale): string
{
    $digits = str_pad((string) $amount, $scale + 1, '0', STR_PAD_LEFT);
    return $scale ? substr($digits, 0, -$scale) . '.' . substr($digits, -$scale) : $digits;
}

function paymay_signed_link(WC_Order $order): string
{
    $id = (string) $order->get_meta('_paymay_id');
    $token = hash_hmac('sha256', 'paymay-checkout:' . $id, $order->get_order_key());
    return add_query_arg(['paymay_checkout' => $id, 'proof' => $token], home_url('/'));
}

function paymay_lookup_order(string $id): ?WC_Order
{
    if (!preg_match('/^pym_([1-9][0-9]*)_[a-f0-9]{24}$/D', $id, $matches)) {
        return null;
    }
    $order = wc_get_order((int) $matches[1]);
    return $order instanceof WC_Order && hash_equals((string) $order->get_meta('_paymay_id'), $id) ? $order : null;
}

function paymay_is_paid(WC_Order $order): bool
{
    $currency = $order->get_currency();
    return $currency === $order->get_meta('_paymay_currency')
        && paymay_total_matches($order)
        && $order->get_date_paid()
        && ($order->is_paid() || $order->has_status('refunded'));
}

function paymay_payment_data(WC_Order $order): array
{
    $expires = (int) $order->get_meta('_paymay_expires');
    $paid = paymay_is_paid($order);
    return [
        'id' => $order->get_meta('_paymay_id'),
        'external_id' => $order->get_meta('_paymay_external_id'),
        'woo_order_number' => (string) $order->get_order_number(),
        'status' => $paid ? 'paid' : ($order->has_status('cancelled') ? 'canceled' : ($expires <= time() ? 'expired' : 'pending')),
        'amount' => (int) $order->get_meta('_paymay_amount'),
        'currency' => $order->get_meta('_paymay_currency'),
        'scale' => paymay_order_scale($order),
        'payment_url' => paymay_signed_link($order),
        'expires_at' => gmdate(DATE_ATOM, $expires),
        'paid_at' => $paid ? gmdate(DATE_ATOM, $order->get_date_paid()->getTimestamp()) : null,
    ];
}

function paymay_read_payment(WP_REST_Request $request)
{
    $client = paymay_api_client($request);
    $order = paymay_lookup_order((string) $request['id']);
    if (!$client || !$order || $order->get_meta('_paymay_client') !== $client['id']) {
        return paymay_error('payment_not_found', 'The payment could not be found.', 404);
    }
    return new WP_REST_Response(paymay_payment_data($order), 200, ['Cache-Control' => 'no-store']);
}

function paymay_checkout_route(): void
{
    // Signed public links and WooCommerce order keys authorize these GET requests without a browser session.
    // phpcs:disable WordPress.Security.NonceVerification.Recommended
    if (isset($_GET['paymay_checkout'], $_GET['proof']) && is_string($_GET['paymay_checkout']) && is_string($_GET['proof'])) {
        $id = sanitize_text_field(wp_unslash($_GET['paymay_checkout']));
        $order = paymay_lookup_order($id);
        $proof = sanitize_text_field(wp_unslash($_GET['proof']));
        if (!$order || !hash_equals(hash_hmac('sha256', 'paymay-checkout:' . $id, $order->get_order_key()), $proof)) {
            wp_die('Payment link is unavailable.', 'Paymay', ['response' => 404]);
        }
        nocache_headers();
        if (paymay_is_paid($order)) {
            paymay_redirect_back($order, 'paid');
            wp_die('This payment has already been confirmed.', 'Paymay', ['response' => 200]);
        }
        if (!paymay_order_payable($order)) {
            paymay_redirect_back($order, 'pending');
            wp_die('This payment link is no longer available.', 'Paymay', ['response' => 410]);
        }
        $client = paymay_clients()[$order->get_meta('_paymay_client')];
        if (!empty($client['direct_gateway'])) {
            paymay_direct_checkout($order);
        }
        wp_safe_redirect($order->get_checkout_payment_url());
        exit;
    }

    if (is_order_received_page()) {
        $order = wc_get_order(absint(get_query_var('order-received')));
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        if ($order instanceof WC_Order && $order->get_meta('_paymay_id') && hash_equals($order->get_order_key(), $key)) {
            paymay_redirect_back($order, paymay_is_paid($order) ? 'paid' : ($order->has_status('failed') ? 'failed' : 'pending'));
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
}

function paymay_return_url(WC_Order $order, string $outcome): string
{
    $url = (string) $order->get_meta('_paymay_return');
    $client = paymay_clients()[$order->get_meta('_paymay_client')] ?? null;
    if (!$client || paymay_client_origin($url) !== $client['origin']) {
        return '';
    }
    return add_query_arg([
        'paymay_id' => $order->get_meta('_paymay_id'),
        'paymay_return' => $outcome,
    ], $url);
}

function paymay_redirect_back(WC_Order $order, string $outcome): void
{
    $url = paymay_return_url($order, $outcome);
    if ($url === '') {
        return;
    }
    nocache_headers();
    if (paymay_redirect_to_validated_url($url)) {
        exit;
    }
}

/**
 * Allow only the host of a return URL or gateway URL already validated by its caller.
 */
function paymay_redirect_to_validated_url(string $url): bool
{
    $host = wp_parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return false;
    }
    $allow_host = static function (array $hosts) use ($host): array {
        $hosts[] = $host;
        return $hosts;
    };
    add_filter('allowed_redirect_hosts', $allow_host);
    try {
        return wp_safe_redirect($url, 303, 'Paymay');
    } finally {
        remove_filter('allowed_redirect_hosts', $allow_host);
    }
}

function paymay_order_payable(WC_Order $order): bool
{
    $client = paymay_clients()[$order->get_meta('_paymay_client')] ?? null;
    $scale = paymay_order_scale($order);
    return $client && $client['enabled'] && $order->needs_payment()
        && strpos($order->get_order_key(), 'wc_order_paymay_') !== 0
        && $order->get_currency() === get_woocommerce_currency()
        && $scale !== null && $scale <= paymay_wc_scale()
        && (int) $order->get_meta('_paymay_expires') > time();
}

function paymay_limit_gateway(array $gateways): array
{
    if (!is_wc_endpoint_url('order-pay')) {
        return $gateways;
    }
    $order = wc_get_order(absint(get_query_var('order-pay')));
    return $order instanceof WC_Order && $order->get_meta('_paymay_id')
        ? array_intersect_key($gateways, [$order->get_meta('_paymay_gateway') => true])
        : $gateways;
}

function paymay_validate_checkout(WC_Order $order): void
{
    if (!$order->get_meta('_paymay_id')) {
        return;
    }
    // WooCommerce verifies the pay form nonce before invoking woocommerce_before_pay_action.
    // phpcs:disable WordPress.Security.NonceVerification.Missing
    $method = isset($_POST['payment_method']) && is_string($_POST['payment_method'])
        ? sanitize_text_field(wp_unslash($_POST['payment_method'])) : '';
    // phpcs:enable WordPress.Security.NonceVerification.Missing
    if ($method !== $order->get_meta('_paymay_gateway') || !paymay_order_payable($order)
        || $order->get_currency() !== $order->get_meta('_paymay_currency')
        || !paymay_total_matches($order)) {
        wp_die('This payment is unavailable. Please return to the originating site.', 'Paymay', ['response' => 409]);
    }
}

function paymay_render_summary(): void
{
    $order = wc_get_order(absint(get_query_var('order-pay')));
    if (!$order instanceof WC_Order || !$order->get_meta('_paymay_id')) {
        return;
    }
    $details = $order->get_meta('_paymay_order_data');
    $scale = paymay_order_scale($order);
    if (empty($details['items']) || $scale === null) {
        return;
    }
    echo '<div class="paymay-summary"><strong>Order summary</strong><ul>';
    foreach ($details['items'] as $item) {
        $line_amount = isset($item['line_total'])
            ? ' · ' . paymay_price($item['line_total'] + ($item['line_tax'] ?? 0), $scale) . ' ' . $order->get_currency()
            : '';
        printf('<li>%s × %s%s</li>', esc_html($item['name']), esc_html((string) $item['quantity']), esc_html($line_amount));
    }
    echo '</ul></div>';
}

function paymay_queue_webhook($order_id): void
{
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order || !$order->get_meta('_paymay_id') || $order->get_meta('_paymay_webhook_delivered')) {
        return;
    }
    $client = paymay_clients()[$order->get_meta('_paymay_client')] ?? null;
    if (!$client || empty($client['webhook']) || empty($client['webhook_secret'])) {
        return;
    }
    $args = [(int) $order_id, 0];
    if (function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action('paymay_deliver_webhook', $args, 'paymay', true);
    } elseif (!wp_next_scheduled('paymay_deliver_webhook', $args)) {
        wp_schedule_single_event(time() + 1, 'paymay_deliver_webhook', $args);
    }
}

function paymay_deliver_webhook(int $order_id, int $attempt): void
{
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order || !$order->get_meta('_paymay_id') || !paymay_is_paid($order) || $order->get_meta('_paymay_webhook_delivered')) {
        return;
    }
    $client = paymay_clients()[$order->get_meta('_paymay_client')] ?? null;
    if (!$client || empty($client['webhook']) || empty($client['webhook_secret'])) {
        return;
    }
    $payment = paymay_payment_data($order);
    unset($payment['payment_url'], $payment['expires_at']);
    $body = wp_json_encode([
        'event_id' => 'evt_' . $payment['id'],
        'type' => 'payment.paid',
        'created_at' => $payment['paid_at'],
        'payment' => $payment,
    ]);
    $now = (string) time();
    $response = wp_safe_remote_post($client['webhook'], [
        'headers' => [
            'Content-Type' => 'application/json',
            'Paymay-Timestamp' => $now,
            'Paymay-Signature' => 'v1=' . hash_hmac('sha256', $now . '.' . $body, $client['webhook_secret']),
        ],
        'body' => $body,
        'timeout' => 10,
        'redirection' => 0,
    ]);
    $code = wp_remote_retrieve_response_code($response);
    if ($code >= 200 && $code < 300) {
        $order->update_meta_data('_paymay_webhook_delivered', time());
        $order->save_meta_data();
        return;
    }
    wc_get_logger()->warning('Webhook delivery failed.', [
        'source' => 'paymay',
        'order_id' => $order_id,
        'http_code' => (int) $code,
        'attempt' => $attempt + 1,
    ]);
    $delays = [60, 300, 1800, 7200];
    if (!isset($delays[$attempt])) {
        return;
    }
    $args = [$order_id, $attempt + 1];
    if (function_exists('as_schedule_single_action')) {
        as_schedule_single_action(time() + $delays[$attempt], 'paymay_deliver_webhook', $args, 'paymay', true);
    } elseif (!wp_next_scheduled('paymay_deliver_webhook', $args)) {
        wp_schedule_single_event(time() + $delays[$attempt], 'paymay_deliver_webhook', $args);
    }
}
