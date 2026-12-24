# Paymay 1.0.0

The first public release includes the Server and Client WordPress plugins, configurable monetary precision, verified browser returns, optional signed webhooks, and retry handling.

Install the ZIP for each WordPress site. Follow the [setup instructions](README.md) and [pilot upgrade guide](docs/paymay-client.md). The [checksums](SHA256SUMS.txt) identify the exact WordPress packages.

The PHP regression suite passed. WordPress Plugin Check's Plugin Repo scan on WordPress 7.2 reported no errors. The Server scan flagged the unprefixed WooCommerce result hook. Paymay invokes the existing WooCommerce hook to preserve the standard gateway redirect behavior.
