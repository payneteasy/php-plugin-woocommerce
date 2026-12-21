# Offline checks

Run `node tests/blocks.js` from the repository root with Node 18 or newer. It exercises checkout validation and the Blocks payment setup callback using simulated React state.

For the PHP suite, use a **disposable** local WordPress site with PHP DOM, WooCommerce, MySQL or MariaDB, WP-CLI and Plugin Check. The script creates orders, notes and logs. It intercepts HTTP requests and email, and uses synthetic payment data. Do not run it on a live store.

1. Set `WP_ENVIRONMENT_TYPE` to `local`, `WP_HTTP_BLOCK_EXTERNAL` and `DISABLE_WP_CRON` to `true` in the test site's wp-config.php.
2. Build with `bash tools/package.sh`. Install the ZIP on the test site and activate WooCommerce, Plugin Check and PaynetEasy Payment Gateway.
3. From the site directory run the following, adjusting the repository path.

```sh
wp eval-file /absolute/path/to/php-plugin-woocommerce/tests/checkout.php
wp plugin check payneteasy-payment-gateway --categories=plugin_repo
wp plugin check payneteasy-payment-gateway --require=./wp-content/plugins/plugin-check/cli.php
```

Before release, test real browser checkout in both layouts with a provider sandbox account. Verify redirects, issuer authentication, webhooks and order status, capture, refund and a 1.x upgrade on staging. These require separate integration tests.

## Reviewing Plugin Check warnings

The following eight findings are expected with Plugin Check 2.2.0. Keep them visible when checking a release.

| Count | Check | Reason |
| --- | --- | --- |
| 1 | NonceVerification.Recommended | Query reads selectors for the read-only log view and values for external payment callbacks. The view checks manage_woocommerce. The return checks the WooCommerce order key and the notification checks the provider signature. Both fetch status from the gateway. A WordPress session nonce cannot authenticate these external requests. Administrative changes use separate nonce and capability checks. |
| 2 | DirectDatabaseQuery.DirectQuery | GET_LOCK and RELEASE_LOCK coordinate concurrent operations for one order on the same database connection. Both statements use prepared parameters. |
| 2 | DirectDatabaseQuery.NoCaching | Both calls change lock ownership. Returning a cached result would skip acquisition or release. |
| 2 | NonPrefixedHooknameFound | woocommerce_credit_card_form_start and woocommerce_credit_card_form_end are WooCommerce extension points for classic checkout. |
| 1 | NonPrefixedHooknameFound | woocommerce_payneteasy_icon is the existing 1.x icon filter. Renaming it would disconnect merchant customizations. |
