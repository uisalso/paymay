<?php

defined('ABSPATH') || exit;

function paymay_zibal_start(WC_Order $order, WC_Payment_Gateway $gateway): void
{
    $active_url = paymay_zibal_active_url($order);
    if ($active_url !== '' && paymay_redirect_to_validated_url($active_url)) {
        exit;
    }

    add_filter('http_request_args', 'paymay_zibal_verify_tls', 100, 2);
    add_filter('WC_Gateway_Zibal_Form', '__return_empty_string', PHP_INT_MAX);
    $buffer_level = ob_get_level();
    ob_start();
    try {
        // The installed Zibal gateway stores the transaction and issues its own redirect.
        $gateway->Send_to_zibal_Gateway($order->get_id());
    } finally {
        while (ob_get_level() > $buffer_level) {
            ob_end_clean();
        }
        remove_filter('WC_Gateway_Zibal_Form', '__return_empty_string', PHP_INT_MAX);
        remove_filter('http_request_args', 'paymay_zibal_verify_tls', 100);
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

// Zibal's server callback has no WordPress session. The matching order key and Zibal's own verification authorize it.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
function paymay_zibal_callback_tls(): void
{
    if (isset($_GET['wc_order']) && is_string($_GET['wc_order']) && paymay_zibal_callback_order(absint($_GET['wc_order']))) {
        add_filter('http_request_args', 'paymay_zibal_verify_tls', 100, 2);
    }
}

function paymay_zibal_callback_order(int $order_id): ?WC_Order
{
    $order = wc_get_order($order_id);
    $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
    return $order instanceof WC_Order && $order->get_meta('_paymay_id')
        && $order->get_payment_method() === 'WC_Gateway_Zibal'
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
        $track = sanitize_text_field(wp_unslash($_GET['trackId']));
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
// phpcs:enable WordPress.Security.NonceVerification.Recommended
