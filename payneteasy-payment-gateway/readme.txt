=== PaynetEasy Payment Gateway ===
Contributors: fe50
Tags: payments, payment gateway, credit cards, woocommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.2
License: MIT
License URI: https://opensource.org/license/mit

For merchants of PaynetEasy-based payment providers: card payments in WooCommerce via the PaynetEasy platform, by payment form or direct card entry.

== Description ==

This plugin is for stores whose payment provider runs on the PaynetEasy payment platform: it connects WooCommerce to the provider's PaynetEasy endpoint for classic and block checkout. Take a payment at checkout or authorize first and capture later. The gateway supports payment status checks and refunds from WooCommerce.

You need WooCommerce, a merchant account and an endpoint configured by your payment provider. Contact [PaynetEasy](https://payneteasy.com/) for access. Availability, processing fees, supported currencies and authentication options depend on your merchant agreement.

= External services =

The plugin contacts the configured PaynetEasy API when a shopper attempts a payment, when the store checks its status (including after a browser return, notification or retry), and when a payment is captured or refunded. Example endpoints are https://sandbox.payneteasy.com/paynet and https://gate.payneteasy.com/paynet. Your provider may supply a different endpoint.

* Payment creation sends order ID, total, currency, item descriptions and amounts, shipping and fee details, discounts and coupon codes, name, billing address, phone, email, IP address, return URL with the order key, and notification URL. If you require a Brazilian CPF, the plugin also sends the CPF and the configured notify URL when set.
* In Form mode, the shopper enters card details on the provider's page. In Direct mode, the store receives and forwards the card number, printed name, expiry and card security code over HTTPS. Direct mode requires an appropriately configured merchant environment.
* Verification can take the shopper to an approved payment or bank page for 3-D Secure. Status, capture and refund requests use merchant and transaction identifiers and, when needed, the amount, currency and refund comment. The provider sends status notifications back to the store.
* The store records payment references, payment form links, status notes and technical logs. Card type, last four digits, authorization code and retrieval reference number may appear in order data and emails. The plugin does not save the full card number or security code in order metadata.

[Service website](https://payneteasy.com/) | [General terms and conditions](https://payneteasy.com/terms3.pdf) | [Website privacy policy](https://payneteasy.com/legal/privacy_policy) | [API documentation](https://doc.payneteasy.com/)

Review your merchant agreement and your provider's data processing terms. The website privacy policy concerns the provider's own website. Explain payment processing and retention in your store's privacy notice.

== Installation ==

1. Install and activate WooCommerce. Use HTTPS for checkout.
2. If upgrading from wc-payneteasy 1.x, back up your store, disable removal of settings on uninstall, then deactivate the old plugin. Keep the old plugin files until the migration is verified.
3. Install and activate PaynetEasy Payment Gateway. Open WooCommerce > Settings > Payments and manage PaynetEasy.
4. Start in sandbox mode. Enter the API URL, endpoint ID or endpoint group ID, login and control key from your provider. For an endpoint group ID select Multicurrency mode, for an endpoint ID keep Single currency mode. Select Form or Direct and configure capture options.
5. Confirm the provider's payment and verification hosts, complete a sandbox transaction and check that notifications reach the store. Test the return flow, a decline and a refund before enabling live mode with separate live credentials.

== Frequently Asked Questions ==

= Will the store keep its 1.x settings? =

The gateway ID wc_payneteasy, the WooCommerce settings key, order metadata and callback routes are unchanged. Version 2 uses a different plugin folder. Do not run both versions together. If the legacy plugin is active, version 2 defers to it. Do not enable data removal when retiring the old copy.

= What if verification uses a separate host? =

Ask the payment provider for the exact HTTPS host names. If issuer domains vary, request a provider-hosted verification page on a stable domain before enabling Direct mode. A developer can add approved host names to the payneteasy_payment_redirect_hosts filter. Do not add host names from incoming requests. The plugin accepts an HTTPS redirect or a single POST form with hidden fields (requires PHP DOM). An unsupported page or an unapproved host stops the handoff and adds an order note. Check the transaction before requesting a new payment.

= Why does the payment not start? =

Open WooCommerce > Status > Logs under wc_payneteasy. If the gateway refused the request with code 2, ask your provider whether your ID is an endpoint ID or an endpoint group ID. An endpoint group ID needs Multicurrency mode, an endpoint ID needs Single currency mode. Then check that the login and control key belong to the same sandbox or live account as the URL.

= What happens if a payment is not confirmed? =

Check the order notes and merchant account before retrying. Keep the return and webhook routes reachable and excluded from page caches. Technical logs are available in WooCommerce > Status > Logs under wc_payneteasy.

== Changelog ==

= 2.0.2 =
* Unique prefixes for the plugin's classes, options, scripts and page elements.
* Notices about the plugin are shown on the Plugins screen only.
* The constant that allows removing data on uninstall is now PAYNETEASY_UNINSTALL_DATA (the old name still works).

= 2.0.1 =
* Status checks from the payment wait page are limited to one every 3 seconds per order; repeated gateway notifications within 3 seconds are answered with a retry.

= 2.0.0 =
* Prepare the WordPress.org distribution and use the WordPress HTTP API and standard update mechanism.
* Validate checkout data on the server and limit submitted fields to the selected payment mode.
* Restrict payment redirects and rebuild supported verification forms without executing remote scripts.
* Improve translation support, logging and compatibility with existing orders.
* Use consistent PaynetEasy naming and plain-language order notes.
