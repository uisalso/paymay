# Development and release

- `paymay-server/paymay-server.php` registers REST routes, handles signed checkout and return links, and queues paid webhooks. `orders.php` owns the payment request, order persistence, and amount checks. `direct.php` follows WooCommerce gateway redirects. `zibal.php` adapts Zibal's receipt and return hooks.
- `paymay-client/paymay-client.php` registers the WooCommerce gateway, webhook receiver, and background reconciliation. `checkout.php` owns quotes, API calls, return routing, and fulfilment reconciliation.
- [OpenAPI 3.1](openapi/paymay-server-v1.json) describes the wire contract. The [Server API guide](paymay-server-api.md) specifies retry behavior and provides examples.

When changing the API, update the schema, guide, and relevant regression test in the same commit. Preserve existing payment IDs, scale snapshots, idempotency behavior, and server-confirmed completion. Keep changes that would alter existing client behavior behind a new API version. Use gateway sandbox accounts and synthetic data for interoperability tests.

## Local checks

```sh
for plugin in paymay-server paymay-client; do
  for source in "$plugin"/*.php; do php -l "$source" || exit 1; done
done
for test in tests/*.php; do php "$test" || exit 1; done
```

The PHP regression suite uses stubs and runs without a WordPress database. For release QA, install the two ZIPs on test WordPress sites with WooCommerce, run WordPress Plugin Check on each plugin, and exercise the standard WooCommerce form, direct handoff, success, failure, and retry with a sandbox gateway.

For each release, use the same version in the PHP header and the readme's `Stable tag`. Keep each ZIP rooted at its plugin directory and include the plugin files, WordPress `readme.txt`, and the repository's `LICENSE`. Use a separate ZIP per plugin. Record checksums on the release branch. After WordPress.org approval, publish the approved contents through the plugin directory's SVN repository with a matching version tag.
