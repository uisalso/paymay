# Paymay Server REST API v1

This reference describes Paymay Server 1.0.0. It is intended for backend developers connecting stores, WordPress plugins, apps, and kiosks. The [OpenAPI document](openapi/paymay-server-v1.json) describes the HTTP interface.

## Configure an integration

On the center, open **WooCommerce → Paymay** and create one payment client per integration. Select the active gateway and a simple virtual payment product with stock management off. Set the allowed HTTPS return origin and copy the client key. Configure decimal places in **General settings**. Keep the key on the application's backend and use a separate signing key if you enable webhooks.

All examples use `https://pay.example.com/wp-json/paymay/v1`. Copy the server's actual base URL. Send `Authorization: Bearer <client-key>` with each API call, and send `Content-Type: application/json` when creating a payment. Keep the client key, signed payment URL and any customer data out of analytics, application logs, emails, and public URLs.

## Start a payment

| Method and path | Purpose | Success |
| --- | --- | --- |
| `GET /configuration` | Read the center's charge currency and decimal scale. | `200` |
| `POST /payments` | Create the center order and get a signed checkout link. | `201` for creation, `200` for an identical retry |
| `GET /payments/{id}` | Fetch the current status for an order owned by the calling client. | `200` |

### Read currency and decimal places

```bash
curl -fsS "$PAYMAY_BASE_URL/configuration" \
  -H "Authorization: Bearer $PAYMAY_CLIENT_KEY"
```

```json
{"currency":"EUR","scale":2}
```

Calculate the final charge on the integration backend. Convert that amount to an integer using the center's scale. At scale 2, 12.34 EUR is sent as `1234`. At scale 0, 12340 IRT is sent as `12340`. At scale 3, 1.234 in the center's currency is sent as `1234`. Apply your own exchange rate and rounding rule before submitting the integer. Include both `currency` and `scale` to detect a configuration change between quoting and creating the payment. Each created payment retains its currency and scale.

### Create the payment

```bash
curl -fsS "$PAYMAY_BASE_URL/payments" \
  -H "Authorization: Bearer $PAYMAY_CLIENT_KEY" \
  -H 'Content-Type: application/json' \
  --data-binary '{
    "external_id":"shop-1042",
    "amount":1234,
    "currency":"EUR",
    "scale":2,
    "return_url":"https://shop.example.com/paymay/return?order=1042",
    "order":{"summary":"Studio print order","items":[{"name":"Studio print","quantity":1,"line_total":1234}]}
  }'
```

| Request field | Contract |
| --- | --- |
| `external_id` | Required. Stable reference unique to this client. Use 1–120 ASCII letters, numbers, dots, underscores or hyphens. Persist it before sending the request. |
| `amount` | Required positive integer in the center's units. Stay within the JSON safe-integer range and the selected gateway's limits. |
| `currency`, `scale` | Optional assertions. For a new payment these must match the center's configuration when supplied. For a retry, they must match the recorded payment. |
| `return_url` | Required HTTPS URL matching the client's registered origin, including its nonstandard port. Paths and queries are allowed. The integration should sign or otherwise bind the return context to its own order. |
| `expires_in` | Optional integer from 60 through 604800 seconds. Omitting it uses the center's configured expiry. |
| `order` | Optional order details. The final amount is always taken from the top-level `amount`. |

Use the same reference and semantic request fields on retries, including the original expiry if it was supplied. The API returns the existing payment for a matching request and sends `409 external_id_conflict` if protected fields differ. After a timeout, retry with the same reference. A new reference represents a new payment and may be charged independently. The payment link expires for new attempts when its validity window ends. Check the original status before creating a replacement.

An example response follows.

```json
{
  "id":"pym_42_111111111111111111111111",
  "external_id":"shop-1042",
  "woo_order_number":"42",
  "status":"pending",
  "amount":1234,
  "currency":"EUR",
  "scale":2,
  "payment_url":"https://pay.example.com/?paymay_checkout=pym_42_111111111111111111111111&proof=EXAMPLE",
  "expires_at":"2026-12-24T05:30:00+00:00",
  "paid_at":null
}
```

### Order details

The optional `order` supports WooCommerce-style `billing` and `shipping` addresses, up to 40 `items`, up to 20 `coupons`, optional `totals`, and up to 20 scalar `metadata` values. Include `summary`, `customer_note`, or `shipping_method` when relevant.

Each item needs a name and quantity from 1 through 999. Optional item amounts (`unit_price`, `line_total`, `line_tax`) use the same integer units as `amount`. `totals`, if supplied, needs `subtotal`, `discount`, `shipping`, `fees`, and `tax`. The breakdown must satisfy `subtotal - discount + shipping + fees + tax = amount`. The center stores the source breakdown alongside its WooCommerce order and uses its configured virtual product for the chargeable line.

## Complete the source order

Send the shopper to the exact `payment_url` returned by Server. The center appends `paymay_id` and `paymay_return` to the registered return URL. The latter is a navigation hint. The source backend calls `GET /payments/{id}`, validates the saved ID, external reference, amount, currency and scale, and fulfils the order once when the response is `paid`. Calls must use the same client's key.

| Payment status | Meaning |
| --- | --- |
| `pending` | A verified payment is not recorded. An individual gateway attempt may have failed while the payment link remains retryable. |
| `paid` | WooCommerce recorded a matching payment. This describes collection; a later refund is managed in WooCommerce. |
| `canceled` | The center order was cancelled. |
| `expired` | The link can no longer begin a new attempt. Check for late confirmation if a transaction was already underway. |

Use the HTTP code and WordPress error `code` to decide how to respond. Examples include `400 invalid_request` or `return_url_not_allowed`, `401 invalid_client_key`, `403 client_paused`, `404 payment_not_found`, `409 external_id_conflict`, `payment_currency_mismatch` or `payment_scale_mismatch`, and `503 payment_unavailable`. Retry transient network or service errors with a bounded delay and the original `external_id`.

## Receive optional paid webhooks

Server POSTs a JSON `payment.paid` event to the configured HTTPS webhook endpoint after recording a verified payment. The event contains `event_id`, `type`, `created_at`, and `payment`. The payment object contains its reference, status, amount, currency, scale, and payment time. The event omits the signed checkout URL and the shopper's billing and shipping details.

- Validate `Paymay-Timestamp` as a Unix timestamp within your replay window. The WooCommerce client allows 300 seconds.
- Verify `Paymay-Signature` as `v1=` followed by the lowercase hexadecimal HMAC-SHA256 of `timestamp + "." + raw_request_body`. Use the 64-character hexadecimal signing key as the text entered in settings. Compare in constant time.
- Deduplicate by `event_id`, confirm the payment over the authenticated API, and reconcile once. Return HTTP `2xx` after durably accepting the event. Delivery can repeat when a response is lost. After a failed delivery, Server schedules retries after approximately 1, 5, 30 and 120 minutes, subject to the site's scheduled task processing.

Maintain an independent status check for outstanding orders. Webhooks speed up confirmation when the shopper does not return.
