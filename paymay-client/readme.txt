=== Paymay Client ===
Contributors: salso
Tags: woocommerce, payments, checkout, payment-gateway, webhook
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Send WooCommerce checkout payments to a Paymay Server you configure and reconcile the result with the original order.

== Description ==

Paymay Client adds a Paymay payment method to WooCommerce. When a shopper selects Paymay, this plugin creates a payment at the configured Paymay Server and opens the returned link. It reconciles the source order with status returned by that server. A webhook is optional. The plugin also checks on browser return and runs scheduled status checks.

A payment center running Paymay Server, an HTTPS API base URL, and a client key are required. The center is configured by the store administrator. A fresh installation does not connect to a preset payment center.

Source and setup guide: https://github.com/uisalso/paymay

== Installation ==

1. Set up Paymay Server on the WooCommerce store that owns the payment gateway.
2. Install and activate Paymay Client on the WooCommerce store that originates the order.
3. Go to WooCommerce → Settings → Payments → Paymay. Enter the center API base URL and client key. Enable the method.
4. Set the amount multiplier if the source store and the center use different units. Enter an optional webhook signing key and copy the webhook URL to the center.
5. Run test payments through the center's gateway before taking customer payments.

== Frequently Asked Questions ==

= What data is sent to the payment center? =

When Paymay processes an order, the client sends the amount, order reference, authorized return link, cart details, and available billing and shipping details to the HTTPS payment center configured by the administrator. The key authenticates these server requests. Paymay Client does not handle card details. The operator chooses the center and the gateway and should describe their data handling in the shop's privacy notice.

= What happens if a customer closes the gateway page? =

WooCommerce checks the remote payment on a schedule. An optional signed webhook from the center can trigger an additional status check without the customer's browser.

= Does it look up exchange rates? =

It uses the multiplier entered by the store administrator and the decimal precision supplied by the center.

= How do I upgrade from the pilot? =

Back up WordPress and finish active payments. Deactivate the legacy client plugin before activating Paymay Client 1.0.0. The Paymay gateway ID and saved order settings are shared. Check the center URL, credentials, conversion multiplier, and optional webhook before taking new payments.

== Changelog ==

= 1.0.0 =

* Initial public release.
* Checkout payment method, explicit center configuration, and currency precision handling.
* Verified order reconciliation, failure retry, and optional signed-webhook receiver.
