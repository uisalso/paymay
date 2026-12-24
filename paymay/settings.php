<?php

defined('ABSPATH') || exit;

function paymay_admin_menu(): void
{
    add_submenu_page('woocommerce', 'Paymay', 'Paymay', 'manage_options', 'paymay', 'paymay_admin_page');
    add_action('woocommerce_admin_order_data_after_order_details', 'paymay_admin_order_details');
}

function paymay_admin_order_details(WC_Order $order): void
{
    if (!$order->get_meta('_paymay_id')) {
        return;
    }
    $details = (array) $order->get_meta('_paymay_order_data');
    unset($details['billing'], $details['shipping']['first_name'], $details['shipping']['last_name'],
        $details['shipping']['company'], $details['shipping']['address_1'], $details['shipping']['address_2'],
        $details['shipping']['city'], $details['shipping']['state'], $details['shipping']['postcode'],
        $details['shipping']['country'], $details['shipping']['phone']);
    echo '<div class="order_data_column"><h3>Paymay</h3>';
    printf('<p><strong>External order</strong> %s</p>', esc_html($order->get_meta('_paymay_external_id')));
    printf('<p><strong>Payment ID</strong> %s</p>', esc_html($order->get_meta('_paymay_id')));
    printf(
        '<details><summary>Source order data</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">%s</pre></details>',
        esc_html(wp_json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
    );
    echo '</div>';
}

function paymay_admin_page(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $clients = paymay_clients();
    $gateways = array_filter(WC()->payment_gateways()->payment_gateways(), static function ($gateway) {
        return $gateway->enabled === 'yes' && !in_array($gateway->id, ['bacs', 'cheque', 'cod'], true);
    });
    $new_key = '';
    $message = '';
    $failed = false;
    $action = isset($_POST['paymay_action']) && is_string($_POST['paymay_action'])
        ? sanitize_key(wp_unslash($_POST['paymay_action']))
        : '';

    if ($action) {
        check_admin_referer('paymay_settings');
        try {
            if ($action === 'general') {
                $ttl = absint($_POST['ttl'] ?? 0);
                if ($ttl < 60 || $ttl > 604800) {
                    throw new InvalidArgumentException('Choose an expiry between 60 and 604800 seconds.');
                }
                update_option('paymay_default_ttl', $ttl, false);
                $message = 'General settings saved.';
            } elseif ($action === 'add') {
                $name = sanitize_text_field(wp_unslash($_POST['client_name'] ?? ''));
                $origin = paymay_client_origin(wp_unslash($_POST['return_origin'] ?? ''));
                $product_id = absint($_POST['product_id'] ?? 0);
                $gateway = sanitize_text_field(wp_unslash($_POST['gateway'] ?? ''));
                $product = wc_get_product($product_id);
                if ($name === '' || strlen($name) > 160 || $origin === '' || !$product || !$product->is_type('simple')
                    || !$product->is_virtual() || $product->managing_stock() || !isset($gateways[$gateway])) {
                    throw new InvalidArgumentException('Choose a name, HTTPS return origin, eligible product, and active online gateway.');
                }
                $webhook = trim(wp_unslash($_POST['webhook'] ?? ''));
                $secret = trim(wp_unslash($_POST['webhook_secret'] ?? ''));
                if ($webhook !== '' && (paymay_client_origin($webhook) === '' || !wp_http_validate_url($webhook)
                    || !preg_match('/^[a-fA-F0-9]{64}$/D', $secret))) {
                    throw new InvalidArgumentException('A webhook needs a reachable HTTPS URL and a 64-digit hexadecimal signing key.');
                }
                $id = bin2hex(random_bytes(6));
                $new_key = 'pmk_' . $id . '_' . bin2hex(random_bytes(24));
                $clients[$id] = [
                    'id' => $id,
                    'name' => $name,
                    'origin' => $origin,
                    'product_id' => $product_id,
                    'gateway' => $gateway,
                    'key_digest' => hash('sha256', $new_key),
                    'enabled' => true,
                    'webhook' => $webhook,
                    'webhook_secret' => $webhook !== '' ? $secret : '',
                ];
                update_option('paymay_clients', $clients, false);
                $message = 'Client added. Copy its key now.';
            } elseif (in_array($action, ['toggle', 'rotate'], true)) {
                $id = sanitize_key(wp_unslash($_POST['client_id'] ?? ''));
                if (!isset($clients[$id])) {
                    throw new InvalidArgumentException('Client not found.');
                }
                if ($action === 'toggle') {
                    $clients[$id]['enabled'] = !$clients[$id]['enabled'];
                    $message = $clients[$id]['enabled'] ? 'Client enabled.' : 'Client paused.';
                } else {
                    $new_key = 'pmk_' . $id . '_' . bin2hex(random_bytes(24));
                    $clients[$id]['key_digest'] = hash('sha256', $new_key);
                    $message = 'Key rotated. Copy the replacement key now.';
                }
                update_option('paymay_clients', $clients, false);
            }
        } catch (Throwable $exception) {
            $failed = true;
            $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Settings could not be saved.';
        }
    }

    ?>
    <div class="wrap">
        <h1>Paymay</h1>
        <p>Payment API <code><?php echo esc_html(rest_url('paymay/v1/payments')); ?></code></p>
        <p>Store currency <strong><?php echo esc_html(get_woocommerce_currency()); ?></strong></p>
        <?php if ($message !== '') : ?>
            <div class="notice <?php echo $failed ? 'notice-error' : 'notice-success'; ?>">
                <p><?php echo esc_html($message); ?></p>
                <?php if ($new_key !== '') : ?><p><code><?php echo esc_html($new_key); ?></code></p><?php endif; ?>
            </div>
        <?php endif; ?>
        <h2>Payment clients</h2>
        <table class="widefat striped">
            <thead><tr><th>Name</th><th>Return origin</th><th>Gateway</th><th>Product ID</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($clients as $client) : ?>
                <tr>
                    <td><?php echo esc_html($client['name']); ?></td>
                    <td><?php echo esc_html($client['origin']); ?></td>
                    <td><?php echo esc_html($client['gateway']); ?></td>
                    <td><?php echo (int) $client['product_id']; ?></td>
                    <td><?php echo $client['enabled'] ? 'Enabled' : 'Paused'; ?></td>
                    <td>
                        <form method="post">
                            <?php wp_nonce_field('paymay_settings'); ?>
                            <input type="hidden" name="client_id" value="<?php echo esc_attr($client['id']); ?>">
                            <button class="button" name="paymay_action" value="toggle"><?php echo $client['enabled'] ? 'Pause' : 'Enable'; ?></button>
                            <button class="button" name="paymay_action" value="rotate">Rotate key</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$clients) : ?><tr><td colspan="6">No payment clients yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <h2>Add payment client</h2>
        <form method="post">
            <?php wp_nonce_field('paymay_settings'); ?>
            <table class="form-table">
                <tr><th><label for="pm-name">Name</label></th><td><input id="pm-name" name="client_name" class="regular-text" required maxlength="160"></td></tr>
                <tr><th><label for="pm-origin">Allowed return origin</label></th><td><input id="pm-origin" name="return_origin" type="url" class="regular-text" placeholder="https://salso.design" required></td></tr>
                <tr><th><label for="pm-product">Virtual product ID</label></th><td><input id="pm-product" name="product_id" type="number" min="1" required></td></tr>
                <tr><th><label for="pm-gateway">Online gateway</label></th><td><select id="pm-gateway" name="gateway" required>
                    <option value="">Select a gateway</option>
                    <?php foreach ($gateways as $gateway) : ?>
                        <option value="<?php echo esc_attr($gateway->id); ?>"><?php echo esc_html($gateway->get_title()); ?></option>
                    <?php endforeach; ?>
                </select></td></tr>
                <tr><th><label for="pm-hook">Webhook URL</label></th><td><input id="pm-hook" name="webhook" type="url" class="regular-text"></td></tr>
                <tr><th><label for="pm-secret">Webhook signing key</label></th><td><input id="pm-secret" name="webhook_secret" type="password" class="regular-text" autocomplete="new-password" maxlength="64"></td></tr>
            </table>
            <button class="button button-primary" name="paymay_action" value="add">Add client</button>
        </form>
        <h2>General settings</h2>
        <form method="post">
            <?php wp_nonce_field('paymay_settings'); ?>
            <p><label for="pm-ttl">Default link expiry in seconds</label>
                <input id="pm-ttl" name="ttl" type="number" min="60" max="604800" value="<?php echo (int) get_option('paymay_default_ttl', 900); ?>">
            </p>
            <button class="button" name="paymay_action" value="general">Save general settings</button>
        </form>
    </div>
    <?php
}
