<?php

defined('ABSPATH') || exit;

function paymay_direct_checkout(WC_Order $order): void
{
    if ($order->get_currency() !== $order->get_meta('_paymay_currency') || !paymay_total_matches($order)) {
        paymay_redirect_back($order, 'failed');
        wp_die('The order total has changed.', 'Paymay', ['response' => 409]);
    }

    header('Referrer-Policy: strict-origin-when-cross-origin');
    $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
    if ($method === 'POST' && isset($_POST['paymay_start'])) {
        $nonce = isset($_POST['paymay_start_nonce']) && is_string($_POST['paymay_start_nonce'])
            ? sanitize_text_field(wp_unslash($_POST['paymay_start_nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'paymay_start_' . $order->get_id())) {
            wp_die(esc_html__('The payment request expired. Open the payment link again.', 'paymay-server'), 'Paymay', ['response' => 403]);
        }
        $outcome = paymay_start_direct_gateway($order);
        paymay_redirect_back($order, $outcome);
        wp_die('The gateway could not start the payment.', 'Paymay', ['response' => 503]);
    }

    // Keep requests from link previews and crawlers from creating gateway transactions.
    if ($method !== 'GET') {
        status_header(405);
        exit;
    }
    status_header(200);
    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!doctype html>
    <html <?php language_attributes(); ?>>
    <head><meta charset="UTF-8"><title>Paymay</title></head>
    <body>
        <form id="paymay-gateway" method="post" action="<?php echo esc_url(paymay_signed_link($order)); ?>">
            <input type="hidden" name="paymay_start" value="1">
            <?php wp_nonce_field('paymay_start_' . $order->get_id(), 'paymay_start_nonce', false); ?>
            <button type="submit"><?php esc_html_e('Continue to payment', 'paymay-server'); ?></button>
        </form>
        <script>document.getElementById('paymay-gateway').submit();</script>
        <p><a href="<?php echo esc_url(paymay_return_url($order, 'pending')); ?>"><?php esc_html_e('Return to the store', 'paymay-server'); ?></a></p>
    </body>
    </html>
    <?php
    exit;
}

function paymay_start_direct_gateway(WC_Order $order): string
{
    global $wpdb;

    $order_id = $order->get_id();
    $lock = 'paymay_direct_' . substr(hash('sha256', $wpdb->prefix . ':' . $order_id), 0, 48);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks must be executed on this connection.
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
        return 'pending';
    }

    try {
        $order = new WC_Order($order_id);
        $order->read_meta_data(true);
        if (paymay_is_paid($order)) {
            return 'paid';
        }
        $client = paymay_clients()[$order->get_meta('_paymay_client')] ?? [];
        $method = (string) $order->get_meta('_paymay_gateway');
        if (!paymay_order_payable($order) || $order->get_payment_method() !== $method
            || $order->get_currency() !== $order->get_meta('_paymay_currency') || !paymay_total_matches($order)) {
            return 'pending';
        }
        wc_maybe_define_constant('WOOCOMMERCE_CHECKOUT', true);
        $gateways = WC()->payment_gateways()->get_available_payment_gateways();
        $gateway = $gateways[$method] ?? null;
        if (empty($client['direct_gateway']) || !$gateway || $gateway->has_fields()) {
            // Let WooCommerce render any required fields and apply its normal checkout checks.
            if (wp_safe_redirect($order->get_checkout_payment_url(), 303, 'Paymay')) {
                exit;
            }
            return 'failed';
        }
        if ($method === 'WC_Gateway_Zibal' && is_callable([$gateway, 'Send_to_zibal_Gateway'])) {
            paymay_zibal_start($order, $gateway);
            return 'failed';
        }
        if (false === $gateway->validate_fields() || wc_notice_count('error') > 0) {
            return 'failed';
        }
        $url = paymay_process_direct_gateway($order, $gateway);
        if ($url !== '' && paymay_redirect_to_validated_url($url)) {
            exit;
        }
        return $order->has_status('failed') ? 'failed' : 'pending';
    } catch (Throwable $exception) {
        wc_get_logger()->warning('Direct gateway startup did not complete.', ['source' => 'paymay', 'order_id' => $order_id]);
        return 'pending';
    } finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection's advisory lock.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function paymay_process_direct_gateway(WC_Order $order, WC_Payment_Gateway $gateway): string
{
    $order_id = $order->get_id();
    $result = $gateway->process_payment($order_id);
    if (!is_array($result) || ($result['result'] ?? '') !== 'success') {
        return '';
    }
    $result['order_id'] = $order_id;
    $result = apply_filters('woocommerce_payment_successful_result', $result, $order_id);
    $url = $result['redirect'] ?? '';
    if (!is_string($url) || preg_match('/[\x00-\x20\\\\]/', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return '';
    }
    $parts = wp_parse_url($url);
    return ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
        && !isset($parts['user']) && !isset($parts['pass']) ? $url : '';
}

