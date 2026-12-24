# Paymay

Paymay connects a WooCommerce store, app, or kiosk to a separate WooCommerce store that accepts the payment. The payment center uses its own configured gateway. The source store keeps its order and reconciles the result with the center.

## Release 1.0.0

| WordPress plugin | Download | Purpose |
| --- | --- | --- |
| [Paymay Server](paymay-server/) | [paymay-server-1.0.0.zip](https://raw.githubusercontent.com/uisalso/paymay/release-1.0.0/paymay-server-1.0.0.zip) | Creates and verifies payments on the store with the gateway. |
| [Paymay Client](paymay-client/) | [paymay-client-1.0.0.zip](https://raw.githubusercontent.com/uisalso/paymay/release-1.0.0/paymay-client-1.0.0.zip) | Adds Paymay as a payment method to a separate WooCommerce store. |

The first public release includes configurable amount precision, direct gateway handoff where the gateway supports it, retry after a failed payment, scheduled reconciliation, and optional signed webhooks. See the [release notes and SHA-256 checksums](https://github.com/uisalso/paymay/tree/release-1.0.0).

## Install in WordPress

1. On the payment center, upload the Server ZIP in **Plugins → Add New → Upload Plugin**. Activate it, then create a payment client under **WooCommerce → Paymay**. Select a simple virtual product with stock management off, an active online gateway and the client’s HTTPS return origin. Copy the client key when it is displayed.
2. On the separate store, upload and activate the Client ZIP. Open **WooCommerce → Settings → Payments → Paymay**, enter the center’s HTTPS API base URL and client key, and enable the method. If the stores use different units, set the multiplier for the amount you want the center to charge.
3. Test payment success and failure with your gateway’s sandbox. Confirm that the client returns to the correct order screen and that the status and amount match.

Both sites require WordPress 6.5 or later, PHP 7.4 or later, and WooCommerce. Use working WooCommerce checkout endpoints and the standard WordPress REST permalink path on the center. For an app or kiosk, install Server and integrate with its API directly.

## Documentation

- [Paymay Server API and integration guide](docs/paymay-server-api.md)
- [OpenAPI 3.1 contract](docs/openapi/paymay-server-v1.json)
- [WooCommerce client setup and pilot upgrades](docs/paymay-client.md)
- [راهنمای راه‌اندازی فارسی](docs/Paymay-Integration-Guide.md)
- [Maintenance and release checks](docs/development.md)

Developed by [Salso Design](https://salso.design/). Source is available under [GPL-2.0-or-later](LICENSE).
