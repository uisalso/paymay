<?php

defined('ABSPATH') || exit;

final class Paymay_Client_Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType
{
    protected $name = 'paymay';

    public function initialize()
    {
        $this->settings = (array) get_option('woocommerce_paymay_settings', []);
    }

    public function is_active()
    {
        $gateway = WC()->payment_gateways()->payment_gateways()[$this->name] ?? null;
        return $gateway instanceof Paymay_Client_Gateway && $gateway->is_available();
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script('paymay-client-blocks', plugins_url('blocks.js', __FILE__),
            ['wc-blocks-registry', 'wc-settings', 'wp-element'], '0.3.1', true);
        return ['paymay-client-blocks'];
    }

    public function get_payment_method_data()
    {
        return [
            'title' => wp_strip_all_tags($this->get_setting('title', 'Paymay')),
            'description' => wp_strip_all_tags($this->get_setting('description', 'Continue to the payment center.')),
            'supports' => ['products'],
        ];
    }
}
