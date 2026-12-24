<?php

defined('ABSPATH') || exit;

function paymay_zibal_supports_direct(string $gateway_id): bool
{
    return $gateway_id === 'WC_Gateway_Zibal';
}

function paymay_zibal_checkout(WC_Order $order): void
{
    if ($order->get_currency() !== $order->get_meta('_paymay_currency') || !paymay_total_matches($order)) {
        paymay_redirect_back($order, 'failed');
        wp_die('The order total has changed.', 'Paymay', ['response' => 409]);
    }

    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['paymay_start'])) {
        paymay_zibal_start($order);
        paymay_redirect_back($order, 'failed');
        wp_die('The gateway could not start the payment.', 'Paymay', ['response' => 503]);
    }

    // Keep requests from link previews and crawlers from creating gateway transactions.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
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
            <button type="submit"><?php esc_html_e('Continue to payment', 'paymay'); ?></button>
        </form>
        <script>document.getElementById('paymay-gateway').submit();</script>
        <p><a href="<?php echo esc_url(paymay_return_url($order, 'pending')); ?>"><?php esc_html_e('Return to the store', 'paymay'); ?></a></p>
    </body>
    </html>
    <?php
    exit;
}

function paymay_zibal_start(WC_Order $order): void
{
    global $wpdb;

    $gateways = WC()->payment_gateways()->payment_gateways();
    $gateway = $gateways['WC_Gateway_Zibal'] ?? null;
    if (!$gateway || !$gateway->is_available() || !is_callable([$gateway, 'Send_to_zibal_Gateway'])) {
        return;
    }

    $order_id = $order->get_id();
    $lock = 'paymay_zibal_' . substr(hash('sha256', $wpdb->prefix . ':' . $order_id), 0, 48);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
        paymay_redirect_back($order, 'pending');
        wp_die('The payment is being opened. Return to the store to check its status.', 'Paymay', ['response' => 409]);
    }
    try {
        $order = new WC_Order($order_id);
        $order->read_meta_data(true);
        if (paymay_is_paid($order)) {
            paymay_redirect_back($order, 'paid');
        }
        if (!paymay_order_payable($order) || $order->get_payment_method() !== $gateway->id
            || $order->get_currency() !== $order->get_meta('_paymay_currency') || !paymay_total_matches($order)) {
            return;
        }
        $active_url = paymay_zibal_active_url($order);
        if ($active_url !== '') {
            wp_redirect($active_url, 303, 'Paymay');
            exit;
        }

        add_filter('http_request_args', 'paymay_zibal_verify_tls', 100, 2);
        add_filter('WC_Gateway_Zibal_Form', '__return_empty_string', PHP_INT_MAX);
        $buffer_level = ob_get_level();
        ob_start();
        try {
            // The installed Zibal gateway stores the transaction and issues its own redirect.
            $gateway->Send_to_zibal_Gateway($order_id);
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
            remove_filter('WC_Gateway_Zibal_Form', '__return_empty_string', PHP_INT_MAX);
            remove_filter('http_request_args', 'paymay_zibal_verify_tls', 100);
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function paymay_zibal_active_url(WC_Order $order): string
{
    $track = (string) $order->get_meta('_zibal_track_id');
    $transactions = (array) $order->get_meta('_zibal_transactions');
    $transaction = $transactions[$track] ?? [];
    $base = $transaction['base_url'] ?? '';
    if (!preg_match('/^[0-9]{1,20}$/D', $track)
        || !in_array($base, ['https://gateway.zibal.ir', 'https://gateway.zibal.io'], true)
        || !in_array($transaction['state'] ?? '', ['requested', 'verification_failed'], true)
        || $track === $order->get_meta('_paymay_zibal_retry_track')) {
        return '';
    }
    return $base . '/start/' . $track;
}

function paymay_zibal_verify_tls(array $args, string $url): array
{
    if (preg_match('~^https://gateway\.zibal\.(?:ir|io)/v1/(?:request|verify)$~D', $url)) {
        $args['sslverify'] = true;
    }
    return $args;
}

function paymay_zibal_receipt_tls(int $order_id): void
{
    $order = wc_get_order($order_id);
    if ($order instanceof WC_Order && $order->get_meta('_paymay_id')) {
        add_filter('http_request_args', 'paymay_zibal_verify_tls', 100, 2);
    }
}

function paymay_zibal_callback_tls(): void
{
    if (isset($_GET['wc_order']) && is_string($_GET['wc_order']) && paymay_zibal_callback_order(absint($_GET['wc_order']))) {
        add_filter('http_request_args', 'paymay_zibal_verify_tls', 100, 2);
    }
}

function paymay_zibal_callback_order(int $order_id): ?WC_Order
{
    $order = wc_get_order($order_id);
    $key = isset($_GET['key']) && is_string($_GET['key']) ? wp_unslash($_GET['key']) : '';
    return $order instanceof WC_Order && $order->get_meta('_paymay_id')
        && paymay_zibal_supports_direct($order->get_payment_method())
        && $key !== '' && hash_equals($order->get_order_key(), $key) ? $order : null;
}

function paymay_zibal_failed_return(int $order_id, $transaction_id, $fault): void
{
    $order = paymay_zibal_callback_order($order_id);
    if (!$order) {
        return;
    }
    $failed = in_array((string) $fault, ['payment_cancelled', '202'], true);
    if ((string) $fault === '202' && isset($_GET['trackId']) && is_string($_GET['trackId'])) {
        $track = wp_unslash($_GET['trackId']);
        if ($track === (string) $order->get_meta('_zibal_track_id')) {
            $order->update_meta_data('_paymay_zibal_retry_track', $track);
            $order->save_meta_data();
        }
    }
    $return_url = paymay_return_url($order, $failed ? 'failed' : 'pending');
    if ($return_url !== '') {
        // Let Zibal finish releasing its verification lock before replacing its checkout redirect.
        add_filter('wp_redirect', static function ($location) use ($return_url) {
            if ($location === wc_get_checkout_url()) {
                nocache_headers();
                return $return_url;
            }
            return $location;
        }, PHP_INT_MAX);
    }
}
