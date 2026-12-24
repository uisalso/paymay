=== Paymay Server ===
Contributors: salso
Tags: woocommerce, payments, checkout, rest-api, webhook
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Accept payments for another WooCommerce store, app, or kiosk through an active gateway on this WooCommerce store.

== Description ==

Paymay Server turns a WooCommerce store into a payment center. An authorized client sends a final amount and an order reference. The server creates a WooCommerce order and returns a hosted payment link. The client can retrieve the payment status over the API.

Configure a virtual product, gateway, and allowed return origin per client. Optionally start a compatible gateway directly or send a signed payment confirmation to the client by webhook. Use Paymay Client for a WooCommerce source store or implement the API in your own app.

Source and integration documentation: https://github.com/uisalso/paymay

== Installation ==

1. Activate WooCommerce and configure its currency, checkout pages, and online payment gateway.
2. Install and activate Paymay Server on the payment center.
3. In WooCommerce → Paymay, add a client. Choose a simple virtual product without stock management, your online gateway, and the HTTPS origin of the client.
4. Save the private connection key on the client backend. Copy the API base URL from the center and test payments with the gateway's sandbox.
5. Optionally configure a webhook and use the same signing key on both systems.

== Frequently Asked Questions ==

= Do I need Paymay Client? =

Paymay Client connects another WooCommerce store. Apps and kiosks may connect directly using the Server REST API.

= Which currencies are supported? =

Paymay uses the center's registered WooCommerce currency and configurable decimal precision. The client supplies the final charge amount. The selected gateway applies its own currency and amount rules.

= Does it create payment links with an external service? =

Paymay Server and its REST API run on your WordPress site. When a shopper starts payment, the WooCommerce gateway you selected communicates with its payment provider under its own terms. If you enable a webhook, Paymay sends the reference, amount, currency, and confirmed status to the HTTPS URL you configure. The webhook does not include billing or card details.

= How do I upgrade from the pilot? =

Back up WordPress and finish active payments. Deactivate the pilot plugin before activating this version. The database options, order records, and REST namespace are shared. See the repository's client and upgrade guide for details.

== Changelog ==

= 1.0.0 =

* Initial public release.
* Client-scoped REST configuration, payment creation and status.
* Currency precision, gateway handoff, client return and optional signed webhooks.
