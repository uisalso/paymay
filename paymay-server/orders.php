<?php

defined('ABSPATH') || exit;

function paymay_address(array $input): array
{
    $keys = ['first_name', 'last_name', 'company', 'email', 'phone', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country'];
    $address = [];
    foreach ($keys as $key) {
        if (!isset($input[$key])) {
            continue;
        }
        if (!is_string($input[$key]) || strlen($input[$key]) > 400) {
            throw new InvalidArgumentException('An address field is invalid.');
        }
        $value = sanitize_text_field($input[$key]);
        if ($key === 'email' && $value !== '' && !is_email($value)) {
            throw new InvalidArgumentException('A supplied email address is invalid.');
        }
        if ($key === 'country' && $value !== '') {
            $value = strtoupper($value);
            if (!array_key_exists($value, WC()->countries->get_countries())) {
                throw new InvalidArgumentException('The country code is invalid.');
            }
        }
        $address[$key] = $value;
    }
    return $address;
}

function paymay_optional_text(array $input, string $key, int $max = 500): string
{
    if (!isset($input[$key])) {
        return '';
    }
    if (!is_string($input[$key]) || strlen($input[$key]) > $max) {
        throw new InvalidArgumentException('An order text field is invalid.');
    }
    return sanitize_textarea_field($input[$key]);
}

function paymay_nonnegative_int($value): bool
{
    return is_int($value) && $value >= 0 && $value <= min(9007199254740991, intdiv(PHP_INT_MAX, 100));
}

function paymay_details(array $input, int $amount): array
{
    $details = [
        'billing' => [],
        'shipping' => [],
        'items' => [],
        'coupons' => [],
        'metadata' => [],
        'summary' => paymay_optional_text($input, 'summary', 3000),
        'customer_note' => paymay_optional_text($input, 'customer_note', 3000),
        'shipping_method' => paymay_optional_text($input, 'shipping_method'),
    ];
    foreach (['billing', 'shipping'] as $type) {
        if (isset($input[$type]) && !is_array($input[$type])) {
            throw new InvalidArgumentException('An address object is invalid.');
        }
        $details[$type] = paymay_address($input[$type] ?? []);
    }
    $items = $input['items'] ?? [];
    if (!is_array($items) || count($items) > 40 || array_values($items) !== $items) {
        throw new InvalidArgumentException('The items must be a list of up to 40 entries.');
    }
    foreach ($items as $item) {
        if (!is_array($item) || !is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || $item['quantity'] > 999) {
            throw new InvalidArgumentException('An item quantity is invalid.');
        }
        $line = [
            'name' => paymay_optional_text($item, 'name', 200),
            'quantity' => $item['quantity'],
            'sku' => paymay_optional_text($item, 'sku', 120),
        ];
        if ($line['name'] === '') {
            throw new InvalidArgumentException('Each item needs a name.');
        }
        foreach (['unit_price', 'line_total', 'line_tax'] as $attribute) {
            if (isset($item[$attribute])) {
                if (!paymay_nonnegative_int($item[$attribute])) {
                    throw new InvalidArgumentException('An item amount is invalid.');
                }
                $line[$attribute] = $item[$attribute];
            }
        }
        foreach (['source_product_id', 'source_variation_id'] as $key) {
            if (is_int($item[$key] ?? null)) {
                $line[$key] = (string) $item[$key];
            } elseif (isset($item[$key])) {
                $line[$key] = paymay_optional_text($item, $key, 120);
            }
        }
        foreach (['source_line_subtotal', 'source_line_total', 'source_line_tax'] as $field) {
            if (!isset($item[$field])) {
                continue;
            }
            if (!is_string($item[$field]) || !preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,12})?$/D', $item[$field])) {
                throw new InvalidArgumentException('A source line amount is invalid.');
            }
            $line[$field] = $item[$field];
        }
        $options = $item['options'] ?? [];
        if (!is_array($options) || count($options) > 15 || array_values($options) !== $options) {
            throw new InvalidArgumentException('Item options must be a list of up to 15 entries.');
        }
        foreach ($options as $option) {
            if (!is_array($option)) {
                throw new InvalidArgumentException('An item option is invalid.');
            }
            $name = paymay_optional_text($option, 'name', 100);
            $value = paymay_optional_text($option, 'value', 300);
            if ($name === '') {
                throw new InvalidArgumentException('An item option needs a name.');
            }
            $line['options'][] = ['name' => $name, 'value' => $value];
        }
        $details['items'][] = $line;
    }
    if (isset($input['totals'])) {
        if (!is_array($input['totals'])) {
            throw new InvalidArgumentException('The totals object is invalid.');
        }
        $totals = [];
        foreach (['subtotal', 'discount', 'shipping', 'fees', 'tax'] as $key) {
            if (!paymay_nonnegative_int($input['totals'][$key] ?? null)) {
                throw new InvalidArgumentException('The order breakdown is invalid.');
            }
            $totals[$key] = $input['totals'][$key];
        }
        if ($totals['subtotal'] - $totals['discount'] + $totals['shipping'] + $totals['fees'] + $totals['tax'] !== $amount) {
            throw new InvalidArgumentException('The order breakdown must equal the payment amount.');
        }
        $details['totals'] = $totals;
    }
    $coupons = $input['coupons'] ?? [];
    if (!is_array($coupons) || count($coupons) > 20 || array_values($coupons) !== $coupons) {
        throw new InvalidArgumentException('The coupon list is invalid.');
    }
    foreach ($coupons as $coupon) {
        $details['coupons'][] = paymay_optional_text(['coupon' => $coupon], 'coupon', 120);
    }
    $metadata = $input['metadata'] ?? [];
    if (!is_array($metadata) || count($metadata) > 20) {
        throw new InvalidArgumentException('The metadata object is invalid.');
    }
    foreach ($metadata as $key => $value) {
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,59}$/D', $key) || !is_scalar($value)) {
            throw new InvalidArgumentException('A metadata field is invalid.');
        }
        $details['metadata'][$key] = is_string($value) ? paymay_optional_text(['value' => $value], 'value') : $value;
    }
    ksort($details['metadata']);
    return $details;
}

function paymay_total_matches(WC_Order $order): bool
{
    $scale = paymay_order_scale($order);
    if ($scale === null) {
        return false;
    }
    $expected = paymay_price((int) $order->get_meta('_paymay_amount'), $scale);
    return wc_format_decimal($order->get_total(), false, true) === wc_format_decimal($expected, false, true);
}

function paymay_wc_order_key(string $digest): string
{
    $encoded = strtr(base64_encode(hex2bin($digest)), '+/', '-_');
    return 'wc_order_' . substr($encoded, 0, 13);
}

function paymay_find_payment_order(string $order_key, string $digest, string $client_id, string $external_id): ?WC_Order
{
    $order_id = wc_get_order_id_by_order_key($order_key);
    if ($order_id) {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order || $order->get_meta('_paymay_client') !== $client_id
            || $order->get_meta('_paymay_external_id') !== $external_id) {
            throw new RuntimeException('Unexpected WooCommerce order key match.');
        }
        return $order;
    }

    $legacy_key = substr('wc_order_paymay_' . $digest, 0, 22);
    $legacy_id = wc_get_order_id_by_order_key($legacy_key);
    $legacy = $legacy_id ? wc_get_order($legacy_id) : null;
    if ($legacy instanceof WC_Order && $legacy->get_meta('_paymay_client') === $client_id
        && $legacy->get_meta('_paymay_external_id') === $external_id) {
        return $legacy;
    }
    return null;
}

function paymay_create_payment(WP_REST_Request $request)
{
    global $wpdb;

    $client = paymay_api_client($request);
    if (!$client) {
        return paymay_error('invalid_client_key', 'A valid Paymay client key is required.', 401);
    }
    if (!$client['enabled']) {
        return paymay_error('client_paused', 'This payment client is paused.', 403);
    }
    if (strlen($request->get_body()) > 65536) {
        return paymay_error('invalid_request', 'The payment request is too large.', 400);
    }
    $data = $request->get_json_params();
    if (!is_array($data)) {
        return paymay_error('invalid_request', 'Send a JSON payment object.', 400);
    }
    $external_id = $data['external_id'] ?? '';
    $requested_currency = $data['currency'] ?? null;
    $requested_scale = $data['scale'] ?? null;
    $amount = $data['amount'] ?? 0;
    $return_url = $data['return_url'] ?? '';
    $ttl = $data['expires_in'] ?? (int) get_option('paymay_default_ttl', 900);
    if (!is_string($external_id) || !preg_match('/^[a-zA-Z0-9_.-]{1,120}$/D', $external_id)
        || ($requested_currency !== null && (!is_string($requested_currency) || $requested_currency === ''))
        || ($requested_scale !== null && (!is_int($requested_scale) || paymay_parse_scale($requested_scale) === null))
        || !paymay_nonnegative_int($amount) || $amount < 1
        || !is_int($ttl) || $ttl < 60 || $ttl > 604800
        || !is_array($data['order'] ?? [])) {
        return paymay_error('invalid_request', 'Check the external ID, amount, currency, expiry, and order data.', 400);
    }
    if (!is_string($return_url) || paymay_client_origin($return_url) !== $client['origin']) {
        return paymay_error('return_url_not_allowed', 'Use the configured HTTPS return origin.', 400);
    }
    try {
        $details = paymay_details($data['order'] ?? [], $amount);
    } catch (InvalidArgumentException $exception) {
        return paymay_error('invalid_request', $exception->getMessage(), 400);
    }

    $digest = hash_hmac('sha256', 'paymay-order:' . $client['id'] . ':' . $external_id, wp_salt('auth'));
    $order_key = paymay_wc_order_key($digest);
    $lock = 'paymay_' . substr(hash('sha256', $wpdb->prefix . ':' . $digest), 0, 52);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks must be executed on this connection.
    $locked = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock));
    if ($locked !== '1') {
        return paymay_error('payment_unavailable', 'Try again with the same external ID.', 503);
    }
    try {
        $order = paymay_find_payment_order($order_key, $digest, $client['id'], $external_id);
        $store_currency = get_woocommerce_currency();
        $currency = $requested_currency ?? ($order ? $order->get_meta('_paymay_currency') : $store_currency);
        $scale = $order ? paymay_order_scale($order) : paymay_store_scale();
        if ($scale === null) {
            return paymay_error('payment_unavailable', 'Check the Paymay decimal places.', 503);
        }
        if ($requested_scale !== null && $requested_scale !== $scale) {
            return paymay_error('payment_scale_mismatch', 'The requested decimal places do not match this payment.', 409);
        }
        $fingerprint = hash('sha256', wp_json_encode([$amount, $currency, $data['expires_in'] ?? null, $return_url, $details]));
        if ($order instanceof WC_Order) {
            if (!hash_equals((string) $order->get_meta('_paymay_fingerprint'), $fingerprint)) {
                return paymay_error('external_id_conflict', 'A payment exists with different parameters.', 409);
            }
            if ($order->get_order_key() !== $order_key) {
                $order->set_order_key($order_key);
                $order->save();
                if ((int) wc_get_order_id_by_order_key($order_key) !== $order->get_id()) {
                    throw new RuntimeException('WooCommerce did not persist the replacement order key.');
                }
            }
            if ($order->get_meta('_paymay_id')) {
                return new WP_REST_Response(paymay_payment_data($order), 200, ['Cache-Control' => 'no-store']);
            }
        }

        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway = $gateways[$client['gateway']] ?? null;
        $product = wc_get_product((int) $client['product_id']);
        if ($currency !== $store_currency) {
            return paymay_error('payment_currency_mismatch', 'Send the final amount in the payment center currency.', 409);
        }
        if (!$gateway || $gateway->enabled !== 'yes' || !$product || !$product->is_type('simple')
            || !$product->is_virtual() || $product->managing_stock() || !isset(get_woocommerce_currencies()[$store_currency])
            || $scale > paymay_wc_scale()) {
            return paymay_error('payment_unavailable', 'Check the client product, WooCommerce currency and gateway.', 503);
        }
        $price = paymay_price($amount, $scale);
        if (!$order instanceof WC_Order) {
            $order = new WC_Order();
            $order->set_order_key($order_key);
            $order->set_created_via('paymay');
            $order->set_currency($currency);
            $order->set_payment_method($gateway);
            $order->set_address($details['billing'], 'billing');
            $shipping = $details['shipping'];
            unset($shipping['email']);
            $order->set_address($shipping, 'shipping');
            $order->set_customer_note($details['customer_note']);
            $order->set_total($price);
            $order->update_meta_data('_paymay_client', $client['id']);
            $order->update_meta_data('_paymay_gateway', $client['gateway']);
            $order->update_meta_data('_paymay_external_id', $external_id);
            $order->update_meta_data('_paymay_amount', $amount);
            $order->update_meta_data('_paymay_currency', $currency);
            $order->update_meta_data('_paymay_scale', $scale);
            $order->update_meta_data('_paymay_return', $return_url);
            $order->update_meta_data('_paymay_expires', time() + $ttl);
            $order->update_meta_data('_paymay_fingerprint', $fingerprint);
            $order->update_meta_data('_paymay_order_data', $details);
            $order->save();
            if ((int) wc_get_order_id_by_order_key($order_key) !== $order->get_id()) {
                throw new RuntimeException('WooCommerce did not persist the order key.');
            }
        }
        if (!$order->get_items()) {
            $line = new WC_Order_Item_Product();
            $line->set_product($product);
            $line->set_quantity(1);
            $line->set_subtotal($price);
            $line->set_total($price);
            $order->add_item($line);
            $order->save();
        }
        if (!$order->get_items() || !paymay_total_matches($order)) {
            return paymay_error('payment_unavailable', 'The WooCommerce total does not match.', 503);
        }
        paymay_add_private_note($order, $details);
        $order->update_meta_data('_paymay_id', 'pym_' . $order->get_id() . '_' . substr($digest, 40));
        $order->save_meta_data();
        return new WP_REST_Response(paymay_payment_data($order), 201, ['Cache-Control' => 'no-store']);
    } catch (Throwable $exception) {
        wc_get_logger()->error('Could not create or recover a payment order.', ['source' => 'paymay']);
        return paymay_error('payment_unavailable', 'Could not create the payment. Retry with the same external ID.', 503);
    } finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection's advisory lock.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function paymay_add_private_note(WC_Order $order, array $details): void
{
    $scale = paymay_order_scale($order);
    $marker = 'Paymay · ' . $order->get_meta('_paymay_external_id');
    foreach (wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'internal']) as $note) {
        if (strtok($note->content, "\n") === $marker) {
            return;
        }
    }
    $lines = [$marker, $details['summary']];
    foreach ($details['items'] as $item) {
        $line = $item['quantity'] . ' × ' . $item['name'];
        if ($item['sku'] !== '') {
            $line .= ' (' . $item['sku'] . ')';
        }
        if ($scale !== null && isset($item['line_total'])) {
            $total = $item['line_total'] + ($item['line_tax'] ?? 0);
            $line .= ' · ' . paymay_price($total, $scale) . ' ' . $order->get_currency();
        }
        $lines[] = $line;
    }
    if (isset($details['metadata']['source_currency'], $details['metadata']['source_total'], $details['metadata']['conversion_multiplier'])) {
        $lines[] = sprintf('Source total: %s %s · Conversion multiplier: %s',
            $details['metadata']['source_total'], $details['metadata']['source_currency'], $details['metadata']['conversion_multiplier']);
    }
    if ($details['shipping_method'] !== '') {
        $lines[] = 'Shipping: ' . $details['shipping_method'];
    }
    if ($details['coupons']) {
        $lines[] = 'Coupons: ' . implode(', ', $details['coupons']);
    }
    $order->add_order_note(implode("\n", array_filter($lines, 'strlen')), false);
}
