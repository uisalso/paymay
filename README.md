# Paymay

Paymay connects an external app, kiosk, or WooCommerce store to a WooCommerce payment center. Customers pay through a gateway configured on the payment center.

| Directory | Plugin | Version |
| --- | --- | --- |
| [`paymay/`](paymay/) | Paymay payment center | 0.1.3 |
| [`paymay-test/`](paymay-test/) | Paymay Client for WooCommerce checkout | 0.3.2 |

## Setup

1. Install and activate WooCommerce on each WordPress site. Both plugins declare PHP 7.4 or newer.
2. On the payment center, install the `paymay/` plugin. Open **WooCommerce → Paymay** to configure a client with its default product, gateway, and allowed return origin.
3. For a separate WooCommerce store, install the `paymay-test/` plugin. Open **WooCommerce → Settings → Payments → Paymay** and enter the payment center’s REST API base URL and client key. Configure the conversion multiplier if the stores use different currencies. The client folder retains its original slug for upgrades from the pilot plugin.
4. For an external app or kiosk, use the REST API described in the [Persian integration guide](docs/Paymay-Integration-Guide.md). The guide describes the draft API and includes planned behavior.

For a Zibal client, enable **Direct payment** in the payment center's client list to skip its WooCommerce payment page. Use Paymay Client 0.3.2 or newer for the failed-payment message and retry page. Deleting a client revokes its API key and retains its WooCommerce orders.

## Local checks

The existing smoke and regression tests use WooCommerce stubs and run without a WordPress installation.

```sh
for test in tests/*.php; do
  php "$test" || exit 1
done
```
