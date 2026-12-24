<?php

defined('ABSPATH') || exit;

function paymay_client_normalize_base(string $url): string
{
    $url = untrailingslashit(trim($url));
    if (strlen($url) > 1024 || filter_var($url, FILTER_VALIDATE_URL) === false
        || preg_match('/[\x00-\x20\\\\]/', $url)) {
        return '';
    }
    $parts = wp_parse_url($url);
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || substr($parts['path'] ?? '', -18) !== '/wp-json/paymay/v1') {
        return '';
    }
    return $url;
}

function paymay_client_settings(): array
{
    $raw = (array) get_option('woocommerce_paymay_settings', []);
    $base = isset($raw['api_base']) && is_string($raw['api_base']) ? paymay_client_normalize_base($raw['api_base']) : '';
    $key = $raw['api_key'] ?? '';
    $multiplier = paymay_client_multiplier((string) ($raw['conversion_multiplier'] ?? '1'));
    if ($base === '' || !is_string($key) || !preg_match('/^pmk_[a-f0-9]{12}_[a-f0-9]{48}$/D', $key)
        || $multiplier === '') {
        return [];
    }
    return ['api_key' => $key, 'api_base' => $base, 'multiplier' => $multiplier];
}

function paymay_client_decimal(string $value): string
{
    if (!preg_match('/^([0-9]{1,14})(?:\.([0-9]{1,12}))?$/D', $value, $parts)) {
        throw new InvalidArgumentException('Paymay requires nonnegative decimal amounts.');
    }
    $whole = ltrim($parts[1], '0') ?: '0';
    $fraction = rtrim($parts[2] ?? '', '0');
    return $fraction === '' ? $whole : $whole . '.' . $fraction;
}

function paymay_client_multiplier(string $value): string
{
    $value = trim($value);
    if (!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,8})?$/D', $value)) {
        return '';
    }
    $decimal = paymay_client_decimal($value);
    return $decimal === '0' ? '' : $decimal;
}

function paymay_client_convert($value, string $multiplier, int $minor_scale): int
{
    [$whole, $fraction] = array_pad(explode('.', paymay_client_decimal((string) ($value === '' ? '0' : $value))), 2, '');
    [$rate_whole, $rate_fraction] = array_pad(explode('.', $multiplier), 2, '');
    $amount = array_reverse(str_split($whole . $fraction));
    $rate = array_reverse(str_split($rate_whole . $rate_fraction));
    $digits = array_fill(0, count($amount) + count($rate), 0);
    foreach ($amount as $i => $a) {
        foreach ($rate as $j => $b) {
            $digits[$i + $j] += (int) $a * (int) $b;
        }
    }
    for ($i = 0, $limit = count($digits) - 1; $i < $limit; $i++) {
        $digits[$i + 1] += intdiv($digits[$i], 10);
        $digits[$i] %= 10;
    }
    $product = ltrim(implode('', array_reverse($digits)), '0') ?: '0';
    $drop = strlen($fraction) + strlen($rate_fraction) - $minor_scale;
    $round_up = false;
    if ($drop > 0) {
        $product = str_pad($product, $drop + 1, '0', STR_PAD_LEFT);
        $round_up = (int) $product[strlen($product) - $drop] >= 5;
        $product = substr($product, 0, -$drop);
    } elseif ($drop < 0) {
        $product .= str_repeat('0', -$drop);
    }
    $product = ltrim($product, '0') ?: '0';
    $limit = (string) min(9007199254740991, intdiv(PHP_INT_MAX, 100));
    if (strlen($product) > strlen($limit)
        || (strlen($product) === strlen($limit) && strcmp($product, $limit) > 0)
        || ($round_up && $product === $limit)) {
        throw new InvalidArgumentException('The converted amount exceeds the Paymay limit.');
    }
    return (int) $product + (int) $round_up;
}

function paymay_client_remote(array $settings, string $method, string $path, array $payload = []): array
{
    $args = [
        'method' => $method,
        'headers' => [
            'Authorization' => 'Bearer ' . $settings['api_key'],
            'Content-Type' => 'application/json',
        ],
        'timeout' => 15,
        'redirection' => 0,
    ];
    if ($method === 'POST') {
        $args['body'] = wp_json_encode($payload);
    }
    $response = wp_safe_remote_request($settings['api_base'] . $path, $args);
    if (is_wp_error($response)) {
        throw new RuntimeException('The Paymay center could not be reached.');
    }
    $code = wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data) || !in_array($code, [200, 201], true)) {
        throw new RuntimeException('The Paymay center rejected the request.', (int) $code);
    }
    return $data;
}

function paymay_client_configuration(array $settings): array
{
    $data = paymay_client_remote($settings, 'GET', '/configuration');
    $currency = $data['currency'] ?? '';
    $scale = $data['scale'] ?? null;
    if (!is_string($currency) || trim($currency) === '' || !is_int($scale) || $scale < 0 || $scale > 8) {
        throw new RuntimeException('The Paymay center did not return valid currency settings.');
    }
    return ['currency' => $currency, 'scale' => $scale];
}

function paymay_client_reference(int $order_id): string
{
    return 'wc-' . substr(hash('sha256', home_url('/')), 0, 12) . '-' . $order_id;
}

function paymay_client_payload(WC_Order $order, array $quote): array
{
    $currency = $quote['currency'];
    $convert = static function ($value) use ($quote): int {
        return paymay_client_convert($value, $quote['multiplier'], $quote['scale']);
    };
    $amount = $convert($order->get_total());
    if ($amount < 1) {
        throw new RuntimeException('The converted payment amount must be positive.');
    }
    $details = [
        'billing' => $order->get_address('billing'),
        'shipping' => $order->get_address('shipping'),
        'items' => [],
        'coupons' => array_values($order->get_coupon_codes()),
        'shipping_method' => $order->get_shipping_method(),
        'customer_note' => $order->get_customer_note(),
        'metadata' => [
            'source_order_number' => (string) $order->get_order_number(),
            'source_system' => 'WooCommerce',
            'source_currency' => $order->get_currency(),
            'source_total' => paymay_client_decimal((string) $order->get_total()),
            'conversion_multiplier' => $quote['multiplier'],
        ],
    ];
    $subtotal = 0;
    foreach ($order->get_items('line_item') as $item) {
        $quantity = (int) $item->get_quantity();
        $line_subtotal = $convert($item->get_subtotal());
        $subtotal += $line_subtotal;
        $line = [
            'name' => $item->get_name(),
            'quantity' => $quantity,
            'source_product_id' => $item->get_product_id(),
            'source_variation_id' => $item->get_variation_id(),
            'source_line_subtotal' => paymay_client_decimal((string) ($item->get_subtotal() ?: '0')),
            'source_line_total' => paymay_client_decimal((string) ($item->get_total() ?: '0')),
            'source_line_tax' => paymay_client_decimal((string) ($item->get_total_tax() ?: '0')),
            'line_total' => $convert($item->get_total()),
            'line_tax' => $convert($item->get_total_tax()),
        ];
        if ($quantity > 0 && $line_subtotal % $quantity === 0) {
            $line['unit_price'] = intdiv($line_subtotal, $quantity);
        }
        $product = $item->get_product();
        if ($product) {
            $line['sku'] = $product->get_sku();
            if ($product->is_type('variation')) {
                foreach ($product->get_variation_attributes() as $name => $value) {
                    $line['options'][] = ['name' => wc_attribute_label(str_replace('attribute_', '', $name)), 'value' => $value];
                }
            }
        }
        $details['items'][] = $line;
    }

    $fee_total = 0;
    $supported_breakdown = true;
    foreach ($order->get_fees() as $fee) {
        if ((float) $fee->get_total() < 0) {
            $supported_breakdown = false;
            break;
        }
        $fee_total += $convert($fee->get_total());
    }
    if ($supported_breakdown) {
        $discount = $convert($order->get_discount_total());
        $shipping = $convert($order->get_shipping_total());
        $tax = $convert($order->get_total_tax());
        $difference = $amount - ($subtotal - $discount + $shipping + $fee_total + $tax);
        if ($difference === 0) {
            $details['totals'] = ['subtotal' => $subtotal, 'discount' => $discount, 'shipping' => $shipping, 'fees' => $fee_total, 'tax' => $tax];
        } else {
            $details['metadata']['conversion_breakdown_difference'] = $difference;
        }
    }

    return [
        'external_id' => paymay_client_reference($order->get_id()),
        'amount' => $amount,
        'currency' => $currency,
        'scale' => $quote['scale'],
        'return_url' => paymay_client_return_url($order),
        'order' => $details,
    ];
}

function paymay_client_start(int $order_id): string
{
    global $wpdb;
    $lock = 'paymay_start_' . substr(hash('sha256', $wpdb->prefix . ':' . $order_id), 0, 48);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks must be executed on this connection.
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
        throw new RuntimeException('Another Paymay request is in progress.');
    }
    try {
        $order = new WC_Order($order_id);
        $settings = paymay_client_settings();
        if (!$order->get_id() || !$order->needs_payment() || $order->get_payment_method() !== 'paymay' || !$settings) {
            throw new RuntimeException('This WooCommerce order is not payable.');
        }
        $expected = $order->get_meta('_paymay_client_payment');
        $source = [
            'source_currency' => $order->get_currency(),
            'source_total' => paymay_client_decimal((string) $order->get_total()),
        ];
        if (is_array($expected) && !empty($expected['id'])) {
            if ($settings['api_base'] !== $expected['api_base'] || !paymay_client_source_matches($order, $expected)) {
                throw new RuntimeException('The pending payment belongs to a different amount, currency or center.');
            }
            $result = paymay_client_remote($settings, 'GET', '/payments/' . rawurlencode($expected['id']));
            $target = $expected;
        } else {
            $quote = $order->get_meta('_paymay_client_quote');
            if (!$quote) {
                $quote = paymay_client_configuration($settings) + $source + [
                    'api_base' => $settings['api_base'],
                    'multiplier' => $settings['multiplier'],
                ];
                $order->update_meta_data('_paymay_client_quote', $quote);
                $order->save_meta_data();
            }
            if ($settings['api_base'] !== $quote['api_base'] || $source['source_currency'] !== $quote['source_currency']
                || $source['source_total'] !== $quote['source_total']) {
                throw new RuntimeException('The source order no longer matches its initial payment quote.');
            }
            $payload = paymay_client_payload($order, $quote);
            $result = paymay_client_remote($settings, 'POST', '/payments', $payload);
            $target = [
                'id' => $result['id'] ?? '',
                'external_id' => $payload['external_id'],
                'amount' => $payload['amount'],
                'currency' => $payload['currency'],
                'scale' => $payload['scale'],
                'api_base' => $settings['api_base'],
                'multiplier' => $quote['multiplier'],
            ] + $source;
        }
        if (!paymay_client_result_matches($result, $target) || empty($result['payment_url'])
            || !in_array($result['status'] ?? '', ['pending', 'paid'], true)) {
            throw new RuntimeException('The payment response did not match the WooCommerce order.');
        }
        $link = wp_parse_url($result['payment_url']);
        $center = wp_parse_url($settings['api_base']);
        if (($link['scheme'] ?? '') !== 'https' || ($link['host'] ?? '') !== ($center['host'] ?? '')
            || ($link['port'] ?? 443) !== ($center['port'] ?? 443) || isset($link['user']) || isset($link['pass'])) {
            throw new RuntimeException('The payment link did not match the configured payment center.');
        }
        $order->update_meta_data('_paymay_client_payment', $target);
        $order->save_meta_data();
        paymay_client_schedule($order_id, 0);
        return $result['payment_url'];
    } finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection's advisory lock.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function paymay_client_result_matches(array $payment, array $expected): bool
{
    $id = $payment['id'] ?? '';
    return is_string($id) && preg_match('/^pym_[1-9][0-9]*_[a-f0-9]{24}$/D', $id)
        && $id === $expected['id'] && ($payment['external_id'] ?? '') === $expected['external_id']
        && ($payment['amount'] ?? null) === $expected['amount'] && ($payment['currency'] ?? '') === $expected['currency']
        && (!array_key_exists('scale', $payment) || !isset($expected['scale']) || $payment['scale'] === $expected['scale']);
}

function paymay_client_source_matches(WC_Order $order, array $expected): bool
{
    if (isset($expected['source_currency'], $expected['source_total'])) {
        return $order->get_currency() === $expected['source_currency']
            && paymay_client_decimal((string) $order->get_total()) === $expected['source_total'];
    }
    // Older clients saved only the currency and amount for EUR, IRR and IRT.
    return $order->get_currency() === $expected['currency']
        && paymay_client_convert($order->get_total(), '1', $expected['currency'] === 'EUR' ? 2 : 0) === $expected['amount'];
}

function paymay_client_return_proof(WC_Order $order): string
{
    return hash_hmac('sha256', 'paymay-client-return:' . $order->get_id() . ':' . $order->get_order_key(), wp_salt('auth'));
}

function paymay_client_return_url(WC_Order $order): string
{
    return add_query_arg([
        'paymay_source_order' => $order->get_id(),
        'return_proof' => paymay_client_return_proof($order),
    ], home_url('/'));
}

function paymay_client_schedule(int $order_id, int $attempt): void
{
    $delays = [60, 120, 300, 900, 1800, 3600, 7200, 14400, 28800, 43200];
    if (!isset($delays[$attempt])) {
        return;
    }
    $args = [$order_id, $attempt];
    $when = time() + $delays[$attempt];
    if (function_exists('as_schedule_single_action')) {
        as_schedule_single_action($when, 'paymay_client_poll', $args, 'paymay-client', true);
    } elseif (!wp_next_scheduled('paymay_client_poll', $args)) {
        wp_schedule_single_event($when, 'paymay_client_poll', $args);
    }
}

function paymay_client_poll(int $order_id, int $attempt): void
{
    if (!paymay_client_sync($order_id)) {
        paymay_client_schedule($order_id, $attempt + 1);
    }
}

function paymay_client_sync(int $order_id): bool
{
    global $wpdb;
    $lock = 'paymay_sync_' . substr(hash('sha256', $wpdb->prefix . ':' . $order_id), 0, 48);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks must be executed on this connection.
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== '1') {
        return false;
    }
    try {
        $order = new WC_Order($order_id);
        $expected = $order->get_meta('_paymay_client_payment');
        if (!$order->get_id() || !is_array($expected) || $order->get_payment_method() !== 'paymay'
            || $order->is_paid() || $order->has_status('refunded')) {
            return true;
        }
        $settings = paymay_client_settings();
        if (!$settings || $settings['api_base'] !== $expected['api_base']) {
            return false;
        }
        $result = paymay_client_remote($settings, 'GET', '/payments/' . rawurlencode($expected['id']));
        if (($result['status'] ?? '') !== 'paid') {
            return ($result['status'] ?? '') === 'canceled';
        }
        if (!paymay_client_result_matches($result, $expected) || !paymay_client_source_matches($order, $expected)) {
            wc_get_logger()->error('Paymay confirmed a payment that did not match the source order.', [
                'source' => 'paymay-client', 'order_id' => $order_id,
            ]);
            return true;
        }
        if (!$order->needs_payment()) {
            if (!$order->get_meta('_paymay_review_paid')) {
                $order->add_order_note('Paymay confirmed payment after the source order stopped accepting payment. Review before fulfilment.');
                $order->update_meta_data('_paymay_review_paid', 1);
                $order->save_meta_data();
            }
            return true;
        }
        return $order->payment_complete($result['id']);
    } catch (Throwable $exception) {
        return false;
    } finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection's advisory lock.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function paymay_client_reconcile_event(array $payment): void
{
    $external_id = $payment['external_id'] ?? '';
    if (!is_string($external_id) || !preg_match('/^wc-[a-f0-9]{12}-([1-9][0-9]*)$/D', $external_id, $match)) {
        return;
    }
    $order_id = (int) $match[1];
    if ($external_id === paymay_client_reference($order_id) && !paymay_client_sync($order_id)) {
        paymay_client_schedule($order_id, 0);
    }
}

// The provider return and WooCommerce payment links use per-order credentials issued before leaving the shop.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
function paymay_client_return(): void
{
    if (!isset($_GET['paymay_source_order'], $_GET['return_proof'])
        || !is_string($_GET['paymay_source_order']) || !is_string($_GET['return_proof'])) {
        return;
    }
    $id = absint($_GET['paymay_source_order']);
    $order = wc_get_order($id);
    if (!$order instanceof WC_Order || $order->get_payment_method() !== 'paymay'
        || !hash_equals(paymay_client_return_proof($order), sanitize_text_field(wp_unslash($_GET['return_proof'])))) {
        nocache_headers();
        wp_die('Payment return link unavailable.', 'Paymay', ['response' => 404]);
    }
    nocache_headers();
    paymay_client_sync($id);
    $order = new WC_Order($id);
    $destination = paymay_client_return_destination($order);
    if ($destination !== '') {
        wp_safe_redirect($destination, 303);
        exit;
    }

    paymay_client_render_pending($order);
}

function paymay_client_return_destination(WC_Order $order): string
{
    if ($order->is_paid() || !$order->needs_payment()) {
        paymay_client_clear_payment_notices();
        return $order->get_checkout_order_received_url();
    }

    $payment = $order->get_meta('_paymay_client_payment');
    $returned_id = isset($_GET['paymay_id']) && is_string($_GET['paymay_id']) ? sanitize_text_field(wp_unslash($_GET['paymay_id'])) : '';
    $outcome = $returned_id !== '' && $returned_id === ($payment['id'] ?? '')
        && isset($_GET['paymay_return']) && is_string($_GET['paymay_return']) ? sanitize_key(wp_unslash($_GET['paymay_return'])) : '';
    if ($outcome === 'failed') {
        paymay_client_clear_payment_notices();
        wc_add_notice(__('Payment was unsuccessful. Please try again below.', 'paymay-client'), 'error', ['paymay_payment' => true]);
        return $order->get_checkout_payment_url();
    }
    return '';
}

function paymay_client_redirect_paid_order(): void
{
    $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
    if ($method !== 'GET' || !is_wc_endpoint_url('order-pay')) {
        return;
    }
    $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
    $order = wc_get_order(absint(get_query_var('order-pay')));
    if ($order instanceof WC_Order && $order->get_payment_method() === 'paymay'
        && paymay_client_paid_retry_destination($order, $key) !== '') {
        nocache_headers();
        paymay_client_clear_payment_notices();
        wp_safe_redirect($order->get_checkout_order_received_url(), 303);
        exit;
    }
}
// phpcs:enable WordPress.Security.NonceVerification.Recommended

function paymay_client_paid_retry_destination(WC_Order $order, string $key): string
{
    return $key !== '' && hash_equals($order->get_order_key(), $key) && $order->is_paid()
        ? $order->get_checkout_order_received_url()
        : '';
}

function paymay_client_clear_payment_notices(): void
{
    $notices = wc_get_notices();
    $legacy = [
        __('Payment was unsuccessful. Please try again below.', 'paymay-client'),
        __('Payment has not been confirmed yet. If you already paid, wait for confirmation before trying again.', 'paymay-client'),
    ];
    foreach ($notices as $type => $entries) {
        $notices[$type] = array_values(array_filter($entries, static function (array $notice) use ($legacy): bool {
            return empty($notice['data']['paymay_payment']) && !in_array($notice['notice'] ?? '', $legacy, true);
        }));
    }
    wc_set_notices($notices);
}

function paymay_client_render_pending(WC_Order $order): void
{
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This counter only controls polling after the signed return has been checked.
    $check = isset($_GET['paymay_check']) && is_string($_GET['paymay_check']) ? min(5, absint($_GET['paymay_check'])) : 0;
    $url = paymay_client_return_url($order);
    $next = add_query_arg('paymay_check', $check + 1, $url);
    status_header(200);
    header('Content-Type: text/html; charset=UTF-8');
    header('Referrer-Policy: same-origin');
    ?>
    <!doctype html>
    <html <?php language_attributes(); ?>>
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php esc_html_e('Checking your payment', 'paymay-client'); ?></title>
        <?php if ($check < 5) : ?><meta http-equiv="refresh" content="3;url=<?php echo esc_url($next); ?>"><?php endif; ?>
    </head>
    <body>
        <main>
            <h1><?php esc_html_e('Checking your payment', 'paymay-client'); ?></h1>
            <p><?php esc_html_e('If you already paid, wait for confirmation before trying again.', 'paymay-client'); ?></p>
            <p><a href="<?php echo esc_url($url); ?>"><?php esc_html_e('Check payment status', 'paymay-client'); ?></a></p>
        </main>
    </body>
    </html>
    <?php
    exit;
}
