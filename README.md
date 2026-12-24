# Paymay

Paymay connects an external app, kiosk, or WooCommerce store to a WooCommerce payment center. Customers pay through a gateway configured on the payment center.

| Directory | Plugin | Version |
| --- | --- | --- |
| [`paymay/`](paymay/) | Paymay payment center | 0.1.5 |
| [`paymay-test/`](paymay-test/) | Paymay Client for WooCommerce checkout | 0.3.4 |

## Setup

1. Install and activate WooCommerce on each WordPress site. Both plugins declare PHP 7.4 or newer.
2. On the payment center, install the `paymay/` plugin. Open **WooCommerce → Paymay** to configure a client with its default product, gateway, and allowed return origin.
3. For a separate WooCommerce store, install the `paymay-test/` plugin. Open **WooCommerce → Settings → Payments → Paymay** and enter the payment center’s REST API base URL and client key. Configure the conversion multiplier if the stores use different currencies. The client folder retains its original slug for upgrades from the pilot plugin.
4. For an external app or kiosk, use the REST API described in the [Persian integration guide](docs/Paymay-Integration-Guide.md). The guide describes the draft API and includes planned behavior.

The center uses the store currency registered in WooCommerce. Before creating a payment, read its `currency` and `scale` from `GET /configuration`. Send the final amount as an integer in the center's units. With two decimal places, 12.34 is sent as `1234`. With zero decimal places, 12,340 is sent as `12340`. You can include `currency` and the integer `scale` in the request to check that the center is still using the expected units.

On the center, **Paymay → General settings → API decimal places** defaults to WooCommerce's configured precision for new installations. Choose a lower precision for whole-unit settlement when WooCommerce displays decimals. Paymay supports up to eight decimal places within WooCommerce's configured precision. Upgrades and existing payments keep their previous amount units. The integration supplies the final amount in the center's currency.

Enable **Direct payment** in the payment center's client list to follow the selected gateway's WooCommerce redirect automatically. Gateways that collect payment information on the center still use their required payment form. A gateway can also request its own WooCommerce receipt step.

An optional webhook sends a signed payment confirmation to the client without waiting for the shopper to return. Copy the webhook URL from the client's payment settings, then add it under **Webhook** for the matching client on the payment center. Both sites use the same 64-character hexadecimal signing key. Without a webhook, the client checks the center on browser return and through scheduled status checks.

## Local checks

The existing smoke and regression tests use WooCommerce stubs and run without a WordPress installation.

```sh
for test in tests/*.php; do
  php "$test" || exit 1
done
```
