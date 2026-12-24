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

function paymay_admin_webhook_settings(string $url, string $secret, array $client = []): array
{
    if ($url === '') {
        return ['webhook' => '', 'webhook_secret' => ''];
    }
    if ($secret === '' && $url === ($client['webhook'] ?? '')) {
        $secret = $client['webhook_secret'] ?? '';
    }
    if (paymay_client_origin($url) === '' || !wp_http_validate_url($url) || !preg_match('/^[a-fA-F0-9]{64}$/D', $secret)) {
        throw new InvalidArgumentException('A webhook needs a reachable HTTPS URL and a 64-digit hexadecimal signing key.');
    }
    return ['webhook' => $url, 'webhook_secret' => $secret];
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
        check_admin_referer('paymay_settings', $action === 'webhook' ? '_paymay_webhook_nonce' : '_wpnonce');
        $webhook_url = isset($_POST['webhook']) && is_string($_POST['webhook']) ? sanitize_text_field(wp_unslash($_POST['webhook'])) : '';
        $webhook_secret = isset($_POST['webhook_secret']) && is_string($_POST['webhook_secret'])
            ? sanitize_text_field(wp_unslash($_POST['webhook_secret'])) : '';
        try {
            if ($action === 'general') {
                $ttl = absint($_POST['ttl'] ?? 0);
                if ($ttl < 60 || $ttl > 604800) {
                    throw new InvalidArgumentException('Choose an expiry between 60 and 604800 seconds.');
                }
                $scale_setting = sanitize_text_field(wp_unslash($_POST['amount_scale'] ?? ''));
                $scale = paymay_parse_scale($scale_setting);
                if ($scale_setting !== 'woocommerce' && ($scale === null || $scale > paymay_wc_scale())) {
                    throw new InvalidArgumentException('Choose WooCommerce decimals or a supported number of decimal places.');
                }
                update_option('paymay_default_ttl', $ttl, false);
                update_option('paymay_amount_scale', $scale_setting, false);
                $message = 'General settings saved.';
            } elseif ($action === 'add') {
                $name = sanitize_text_field(wp_unslash($_POST['client_name'] ?? ''));
                $origin = paymay_client_origin(esc_url_raw(wp_unslash($_POST['return_origin'] ?? '')));
                $product_id = absint($_POST['product_id'] ?? 0);
                $gateway = sanitize_text_field(wp_unslash($_POST['gateway'] ?? ''));
                $product = wc_get_product($product_id);
                if ($name === '' || strlen($name) > 160 || $origin === '' || !$product || !$product->is_type('simple')
                    || !$product->is_virtual() || $product->managing_stock() || !isset($gateways[$gateway])) {
                    throw new InvalidArgumentException('Choose a name, HTTPS return origin, eligible product, and active online gateway.');
                }
                $webhook = paymay_admin_webhook_settings($webhook_url, $webhook_secret);
                $id = bin2hex(random_bytes(6));
                $new_key = 'pmk_' . $id . '_' . bin2hex(random_bytes(24));
                $clients[$id] = [
                    'id' => $id,
                    'name' => $name,
                    'origin' => $origin,
                    'product_id' => $product_id,
                    'gateway' => $gateway,
                    'direct_gateway' => isset($_POST['direct_gateway']),
                    'key_digest' => hash('sha256', $new_key),
                    'enabled' => true,
                ] + $webhook;
                update_option('paymay_clients', $clients, false);
                $message = 'Client added. Copy its key now.';
            } elseif (in_array($action, ['toggle', 'rotate', 'delivery', 'webhook', 'delete'], true)) {
                $id = sanitize_key(wp_unslash($_POST['client_id'] ?? ''));
                if (!isset($clients[$id]) || !empty($clients[$id]['deleted_at'])) {
                    throw new InvalidArgumentException('Client not found.');
                }
                if ($action === 'toggle') {
                    $clients[$id]['enabled'] = !$clients[$id]['enabled'];
                    $message = $clients[$id]['enabled'] ? 'Client enabled.' : 'Client paused.';
                } elseif ($action === 'rotate') {
                    $new_key = 'pmk_' . $id . '_' . bin2hex(random_bytes(24));
                    $clients[$id]['key_digest'] = hash('sha256', $new_key);
                    $message = 'Key rotated. Copy the replacement key now.';
                } elseif ($action === 'delivery') {
                    $clients[$id]['direct_gateway'] = empty($clients[$id]['direct_gateway']);
                    $message = 'Payment flow updated.';
                } elseif ($action === 'webhook') {
                    $clients[$id] = array_replace($clients[$id], paymay_admin_webhook_settings($webhook_url, $webhook_secret, $clients[$id]));
                    $message = 'Webhook settings saved.';
                } else {
                    // Keep the registered return origin and webhook for payments already issued.
                    $clients[$id]['enabled'] = false;
                    $clients[$id]['key_digest'] = '';
                    $clients[$id]['deleted_at'] = time();
                    $message = 'Client removed and its connection key revoked.';
                }
                update_option('paymay_clients', $clients, false);
            }
        } catch (Throwable $exception) {
            $failed = true;
            $message = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Settings could not be saved.';
        }
    }

    $visible_clients = array_filter($clients, static function (array $client): bool {
        return empty($client['deleted_at']);
    });
    $scale_setting = get_option('paymay_amount_scale', 'woocommerce');
    $scale = paymay_store_scale();
    ?>
    <div class="wrap">
        <h1>Paymay</h1>
        <p>Payment center API URL <code><?php echo esc_html(untrailingslashit(rest_url('paymay/v1'))); ?></code></p>
        <p class="description">Copy the base URL and the client key into WooCommerce → Settings → Payments → Paymay on the client site. Copy the key when it appears after adding or rotating a client.</p>
        <p>Store currency <strong><?php echo esc_html(get_woocommerce_currency()); ?></strong>.
            <?php if ($scale !== null) : ?>
                API decimal places <strong><?php echo esc_html((string) $scale); ?></strong>.
                Send the final amount in the center's units. For example, <?php echo esc_html(paymay_price(1234, $scale)); ?> is sent as <code>1234</code>.
            <?php else : ?>
                Adjust the Paymay decimal places in General settings.
            <?php endif; ?>
        </p>
        <?php if ($message !== '') : ?>
            <div class="notice <?php echo $failed ? 'notice-error' : 'notice-success'; ?>">
                <p><?php echo esc_html($message); ?></p>
                <?php if ($new_key !== '') : ?><p><code><?php echo esc_html($new_key); ?></code></p><?php endif; ?>
            </div>
        <?php endif; ?>
        <h2>Payment clients</h2>
        <p class="description">Pause blocks new payments. Delete revokes the connection key and removes the client from this list. Existing WooCommerce orders are retained.</p>
        <table class="widefat striped">
            <thead><tr><th>Name</th><th>Return origin</th><th>Gateway</th><th>Product ID</th><th>Payment flow</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($visible_clients as $client) : ?>
                <tr>
                    <td><?php echo esc_html($client['name']); ?></td>
                    <td><?php echo esc_html($client['origin']); ?></td>
                    <td><?php echo esc_html($client['gateway']); ?></td>
                    <td><?php echo (int) $client['product_id']; ?></td>
                    <td><?php echo !empty($client['direct_gateway']) ? 'Direct to gateway' : 'WooCommerce payment page'; ?></td>
                    <td><?php echo $client['enabled'] ? 'Enabled' : 'Paused'; ?></td>
                    <td>
                        <form method="post">
                            <?php wp_nonce_field('paymay_settings'); ?>
                            <input type="hidden" name="client_id" value="<?php echo esc_attr($client['id']); ?>">
                            <button class="button" name="paymay_action" value="toggle"><?php echo $client['enabled'] ? 'Pause' : 'Enable'; ?></button>
                            <button class="button" name="paymay_action" value="rotate">Rotate key</button>
                            <button class="button" name="paymay_action" value="delivery"><?php echo empty($client['direct_gateway']) ? 'Enable direct payment' : 'Use payment page'; ?></button>
                            <button class="button button-link-delete" name="paymay_action" value="delete" onclick="return confirm('Remove this client and revoke its connection key? Existing orders will be kept.');">Delete</button>
                        </form>
                        <details>
                            <summary>Webhook (<?php echo empty($client['webhook']) ? 'off' : 'configured'; ?>)</summary>
                            <form method="post">
                                <?php wp_nonce_field('paymay_settings', '_paymay_webhook_nonce'); ?>
                                <input type="hidden" name="client_id" value="<?php echo esc_attr($client['id']); ?>">
                                <p><label>Client webhook URL <input name="webhook" type="url" value="<?php echo esc_attr($client['webhook'] ?? ''); ?>"></label></p>
                                <p><label>Signing key <input name="webhook_secret" type="password" maxlength="64" autocomplete="new-password"></label></p>
                                <p class="description">Use the same signing key on both sites. Leave the key blank to retain it for the current URL. Clear the URL to turn the webhook off.</p>
                                <button class="button" name="paymay_action" value="webhook">Save webhook</button>
                            </form>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$visible_clients) : ?><tr><td colspan="7">No payment clients yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <h2>Add payment client</h2>
        <form method="post">
            <?php wp_nonce_field('paymay_settings'); ?>
            <table class="form-table">
                <tr><th><label for="pm-name">Name</label></th><td><input id="pm-name" name="client_name" class="regular-text" required maxlength="160"><p class="description">Use a name that identifies the connected shop, app, or kiosk.</p></td></tr>
                <tr><th><label for="pm-origin">Allowed return origin</label></th><td><input id="pm-origin" name="return_origin" type="url" class="regular-text" placeholder="https://shop.example.com" required><p class="description">Enter the client site's HTTPS origin. The hostname and port must match the client's return URL.</p></td></tr>
                <tr><th><label for="pm-product">Virtual product ID</label></th><td><input id="pm-product" name="product_id" type="number" min="1" required><p class="description">Use a simple, virtual product on this store with stock tracking turned off. The order uses the amount sent by the client.</p></td></tr>
                <tr><th><label for="pm-gateway">Online gateway</label></th><td><select id="pm-gateway" name="gateway" required>
                    <option value="">Select a gateway</option>
                    <?php foreach ($gateways as $gateway) : ?>
                        <option value="<?php echo esc_attr($gateway->id); ?>"><?php echo esc_html($gateway->get_title()); ?></option>
                    <?php endforeach; ?>
                </select><p class="description">Choose the active online payment gateway that this client will use.</p></td></tr>
                <tr><th>Payment flow</th><td><label><input name="direct_gateway" type="checkbox" value="1"> Start the selected gateway directly</label><p class="description">Paymay follows the gateway's checkout redirect. If the gateway requires customer input on this store, WooCommerce shows the required payment form.</p></td></tr>
                <tr><th><label for="pm-hook">Webhook URL</label></th><td><input id="pm-hook" name="webhook" type="url" class="regular-text"><p class="description">Optional. Copy the webhook URL from the client settings to notify the client of a confirmed payment even if the shopper closes their browser.</p></td></tr>
                <tr><th><label for="pm-secret">Webhook signing key</label></th><td><input id="pm-secret" name="webhook_secret" type="password" class="regular-text" autocomplete="new-password" maxlength="64"><p class="description">Enter the same 64-character hexadecimal signing key on both sites if you use a webhook.</p></td></tr>
            </table>
            <button class="button button-primary" name="paymay_action" value="add">Add client</button>
        </form>
        <h2>General settings</h2>
        <form method="post">
            <?php wp_nonce_field('paymay_settings'); ?>
            <p><label for="pm-amount-scale">API decimal places</label>
                <select id="pm-amount-scale" name="amount_scale">
                    <option value="woocommerce" <?php selected($scale_setting, 'woocommerce'); ?>>Use WooCommerce decimals (<?php echo esc_html((string) paymay_wc_scale()); ?>)</option>
                    <?php for ($decimals = 0; $decimals <= paymay_wc_scale(); $decimals++) : ?>
                        <option value="<?php echo esc_attr((string) $decimals); ?>" <?php selected($scale_setting, (string) $decimals); ?>><?php echo esc_html((string) $decimals); ?></option>
                    <?php endfor; ?>
                </select>
            </p>
            <p class="description">Choose 0 for whole amounts. The API reports this setting in <code>GET /configuration</code>. A change applies to new payments.</p>
            <p><label for="pm-ttl">Default link expiry in seconds</label>
                <input id="pm-ttl" name="ttl" type="number" min="60" max="604800" value="<?php echo (int) get_option('paymay_default_ttl', 900); ?>">
            </p>
            <p class="description">How long a new payment link can start a payment when the client supplies no expiry. Default: 900 seconds (15 minutes).</p>
            <button class="button" name="paymay_action" value="general">Save general settings</button>
        </form>
    </div>
    <?php
}
