# Paymay Client for WooCommerce

Paymay Client sends the order to a Paymay Server chosen by the merchant. The client WooCommerce order remains the record used for fulfilment. The Server holds its own WooCommerce payment order.

## Connect a store

1. On the center, create a client under **WooCommerce → Paymay**. Use the source store's exact HTTPS origin, including its nonstandard port if it has one. Select the virtual payment product and the gateway. Copy the generated client key.
2. On the source store, open **WooCommerce → Settings → Payments → Paymay**. Paste the API base shown by the center, for example `https://pay.example.com/wp-json/paymay/v1`. Enter the client key and enable the method.
3. Set the conversion multiplier. It multiplies the total before Paymay converts it to the center's integer units. Use `1` when units match. The merchant supplies any required exchange rate.
4. For optional webhooks, copy the URL shown by the client to the center's client record and enter the same separate 64-character hexadecimal signing key on both sites. The API client key and webhook key serve different purposes.
5. Run a sandbox payment for success, failure and retry. Confirm the charged amount in the gateway and the source order's status in WooCommerce.

The initial payment quote is saved with the source order. A retry uses the original amount, currency, center and order reference. A payment with an amount or identity mismatch does not trigger fulfilment.

## Browser return and background checks

The center redirects to the signed client return link. Client confirms the result by reading the payment from Server. A confirmed payment opens the order confirmation, a failed attempt opens the order payment form, and an uncertain result opens a short status-check page. WooCommerce scheduled checks also reconcile incomplete payments.

A valid signed webhook triggers the same server-to-server reconciliation. The webhook payload alone does not mark the order paid. Run the normal WordPress cron or WooCommerce Action Scheduler processing on the client and center for background delivery and checks.

## Upgrade a pilot site

Release 1.0.0 uses the directory names `paymay-server` and `paymay-client`. WordPress will see these as different plugin entries from the pilot directories `paymay` and `paymay-test`.

1. Back up the WordPress database and plugin folders, and let active payments settle.
2. On the center, deactivate the old Paymay plugin. Upload and activate Paymay Server 1.0.0. Check the client list, configured gateways, and API precision.
3. On the source store, deactivate the old Paymay Client or Paymay Test Client before activating Paymay Client 1.0.0. Check its URL, key, enablement, multiplier, and webhook settings.
4. Test a new payment and verify one existing payment by its original ID. Keep the deactivated pilot ZIPs with your backup until the upgrade is verified.

Authorization keys, the `paymay` WooCommerce gateway ID, order metadata, and API paths are preserved. The old client webhook route under `/paymay-test/v1/webhook` remains available for existing connections. Use `/paymay/v1/webhook` for new configurations.
