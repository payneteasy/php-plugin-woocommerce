# PaynetEasy Payment Gateway for WooCommerce

The 2.x WordPress.org package is built from `payneteasy-payment-gateway/`. See [readme.txt](payneteasy-payment-gateway/readme.txt) for installation, upgrade instructions and the external services disclosure.

## Moving from 1.x

Deactivate `wc-payneteasy` before activating version 2. Keep the old settings and do not enable data deletion during migration. The gateway ID, option key and payment routes remain unchanged. Version 2 does not fetch plugin updates from GitHub.

Confirm the redirect hosts with your provider. To extend the list for issuer authentication, use a site plugin with the provider's exact host names.

```php
add_filter( 'payneteasy_payment_redirect_hosts', static function ( $hosts ) {
    $hosts[] = 'issuer.example.org'; // Replace with a verified host.
    return $hosts;
} );
```

## Building and checking

Run `bash tools/package.sh` from the repository root. Install the resulting ZIP on a disposable WordPress site with WooCommerce and Plugin Check. Run the tests on that site as described in [tests/README.md](tests/README.md). Never run payment tests on a production store.

A branch push does not release a version. The GitHub release workflow accepts version tags from main. Publishing to WordPress.org is a separate step.
