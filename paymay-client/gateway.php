<?php

defined('ABSPATH') || exit;

final class Paymay_Client_Gateway extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = 'paymay';
        $this->method_title = 'Paymay';
        $this->method_description = 'Send WooCommerce orders to your Paymay payment center.';
        $this->has_fields = false;
        $this->supports = ['products'];
        $this->init_form_fields();
        $this->init_settings();
        $this->enabled = $this->get_option('enabled', 'no');
        $this->title = $this->get_option('title', 'Paymay');
        $this->description = $this->get_option('description', 'Continue to the payment center to pay for your order.');
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
    }

    public function init_form_fields()
    {
        $this->form_fields = [
            'enabled' => ['title' => 'Enable', 'type' => 'checkbox', 'label' => 'Enable Paymay', 'default' => 'no'],
            'title' => ['title' => 'Checkout title', 'type' => 'text', 'default' => 'Paymay'],
            'description' => ['title' => 'Checkout description', 'type' => 'textarea',
                'default' => 'Continue to the payment center to pay for your order.'],
            'api_base' => ['title' => 'Payment center API URL', 'type' => 'url', 'default' => '',
                'description' => 'Copy the base URL shown in the payment center’s Paymay settings. Paymay adds the endpoint paths automatically.'],
            'api_key' => ['title' => 'Client key', 'type' => 'password'],
            'conversion_multiplier' => ['title' => 'Currency conversion multiplier', 'type' => 'text', 'default' => '1',
                'description' => 'Paymay multiplies the WooCommerce amount by this number. Use 1 when both stores use the same units. The payment center supplies its currency.'],
            'webhook_secret' => ['title' => 'Webhook signing key', 'type' => 'password',
                'description' => 'Optional. The webhook notifies this store when a payment is confirmed, even if the shopper closes their browser. Enter the same signing key on both sites and give the payment center this webhook URL: ' . rest_url('paymay/v1/webhook')],
        ];
    }

    public function generate_password_html($key, $data)
    {
        $description = $data['description'] ?? '';
        if ($this->get_option($key, '') !== '') {
            $description .= ' A value is saved. Leave blank to keep it.';
        }
        $data['description'] = trim($description);
        $field_key = $this->get_field_key($key);
        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><label for="<?php echo esc_attr($field_key); ?>"><?php echo esc_html($data['title']); ?></label></th>
            <td class="forminp"><fieldset><input class="regular-input" type="password" id="<?php echo esc_attr($field_key); ?>"
                name="<?php echo esc_attr($field_key); ?>" autocomplete="new-password" value="">
                <?php if ($data['description'] !== '') : ?><p class="description"><?php echo esc_html($data['description']); ?></p><?php endif; ?>
            </fieldset></td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function validate_password_field($key, $value)
    {
        $value = is_string($value) ? trim(wp_unslash($value)) : '';
        if ($value === '') {
            return $this->get_option($key, '');
        }
        $pattern = $key === 'api_key'
            ? '/^pmk_[a-f0-9]{12}_[a-f0-9]{48}$/D'
            : '/^[a-fA-F0-9]{64}$/D';
        if (!preg_match($pattern, $value)) {
            throw new Exception('The Paymay key format is invalid.');
        }
        return $value;
    }

    public function validate_api_base_field($key, $value)
    {
        $base = paymay_client_normalize_base(is_string($value) ? wp_unslash($value) : '');
        $previous_base = paymay_client_normalize_base((string) $this->get_option('api_base', ''));
        if ($base === '' && ($previous_base !== '' || (is_string($value) && trim($value) !== ''))) {
            throw new Exception('Use the HTTPS Paymay API base ending in /wp-json/paymay/v1.');
        }
        $key_field = $this->get_field_key('api_key');
        // WooCommerce verifies the settings nonce before calling this field validator.
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $posted_key = isset($_POST[$key_field]) && is_string($_POST[$key_field])
            ? sanitize_text_field(wp_unslash($_POST[$key_field])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if ($base !== $previous_base && !preg_match('/^pmk_[a-f0-9]{12}_[a-f0-9]{48}$/D', $posted_key)) {
            throw new Exception('Enter the new client key when changing payment center.');
        }
        return $base;
    }

    public function validate_conversion_multiplier_field($key, $value)
    {
        $multiplier = paymay_client_multiplier(is_string($value) ? wp_unslash($value) : '');
        if ($multiplier === '') {
            throw new Exception('Enter a positive multiplier using up to 10 integer and 8 decimal digits.');
        }
        return $multiplier;
    }

    public function admin_options()
    {
        parent::admin_options();
        $settings = paymay_client_settings();
        if (!$settings) {
            return;
        }
        try {
            $center = paymay_client_configuration($settings);
            $minor = paymay_client_convert('10', $settings['multiplier'], $center['scale']);
            $converted = wc_format_localized_decimal(number_format($minor / (10 ** $center['scale']), $center['scale'], '.', ''));
            printf(
                '<p class="description">Payment center currency: <strong>%s</strong>. Conversion example: %s %s × %s = %s %s.</p>',
                esc_html($center['currency']), esc_html('10'), esc_html(get_woocommerce_currency()),
                esc_html($settings['multiplier']), esc_html($converted), esc_html($center['currency'])
            );
        } catch (Throwable $exception) {
            echo '<p class="description">The payment center currency could not be verified. Check the center URL and client key.</p>';
        }
    }

    public function is_available()
    {
        return parent::is_available() && (bool) paymay_client_settings();
    }

    public function process_payment($order_id)
    {
        try {
            if ($this->get_option('enabled', 'no') !== 'yes') {
                throw new RuntimeException('Paymay is not available for this checkout.');
            }
            $redirect = paymay_client_start((int) $order_id);
            return ['result' => 'success', 'redirect' => $redirect];
        } catch (Throwable $exception) {
            wc_get_logger()->warning('Paymay checkout did not start.', [
                'source' => 'paymay-client',
                'order_id' => (int) $order_id,
                'error_type' => get_class($exception),
                'error_code' => (int) $exception->getCode(),
            ]);
            wc_add_notice('Paymay could not start this payment. Check the conversion settings or try again.', 'error');
            return ['result' => 'failure'];
        }
    }
}
