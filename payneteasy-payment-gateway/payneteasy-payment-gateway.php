<?php
/**
 * Plugin Name: PaynetEasy Payment Gateway
 * Plugin URI: https://github.com/payneteasy/php-plugin-woocommerce
 * Description: Accept card payments through PaynetEasy in WooCommerce using a hosted payment form or direct checkout.
 * Version: 2.0.2
 * Author: PaynetEasy
 * Author URI: https://payneteasy.com/
 * Text Domain: payneteasy-payment-gateway
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License: MIT
 * License URI: https://opensource.org/license/mit
 *
 * @package Payneteasy_WooCommerce
 */

declare(strict_types=1);

if (!defined('ABSPATH')) exit;

/**
 * Notices about the plugin itself are shown on the Plugins screen only, to users who manage plugins.
 */
function payneteasy_on_plugins_screen(): bool {
	$screen = function_exists('get_current_screen') ? get_current_screen() : null;
	return $screen && in_array($screen->id, ['plugins', 'plugins-network'], true) && current_user_can('activate_plugins');
}

// Only one gateway may handle the existing wc_payneteasy callbacks and settings.
if (in_array('wc-payneteasy/wc-payneteasy.php', (array)get_option('active_plugins'), true)
	|| (is_multisite() && isset(get_site_option('active_sitewide_plugins')['wc-payneteasy/wc-payneteasy.php']))) {
	add_action('admin_notices', static function () {
		if (payneteasy_on_plugins_screen())
			echo '<div class="notice notice-warning"><p>'.esc_html__('Deactivate the legacy wc-payneteasy plugin to enable PaynetEasy Payment Gateway 2.', 'payneteasy-payment-gateway').'</p></div>';
	});
	return;
}

define('PAYNETEASY_PLUGIN_CLASS', 'Payneteasy_Gateway');
define('PAYNETEASY_PLUGIN_VERSION', get_file_data(__FILE__, ['version' => 'Version'])['version']);
define('PAYNETEASY_PLUGIN_URL', plugin_dir_url(__FILE__));
define('PAYNETEASY_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('PAYNETEASY_PLUGIN_ID', 'wc_payneteasy');

require_once __DIR__.'/Payneteasy.lib.php';
require_once __DIR__.'/WC_Payneteasy/Checkout.php';
require_once __DIR__.'/WC_Payneteasy/Redirect.php';
require_once __DIR__.'/WC_Payneteasy/Query.php';
use Payneteasy\Gateway\PneApi;
use Payneteasy\Gateway\PneConfig;
use Payneteasy\Gateway\PneException;
use Payneteasy\Gateway\PneTransportException;
use Payneteasy\Gateway\Checkout;
use Payneteasy\Gateway\Redirect;
use Payneteasy\Gateway\Query;

add_action('admin_init', static function () {
	if (function_exists('wp_add_privacy_policy_content')) {
		wp_add_privacy_policy_content('PaynetEasy', wp_kses_post(wpautop(__(
			'We send your contact and billing details, IP address, order contents, discounts, total, currency and payment references to our PaynetEasy service provider to process payments and refunds. If required, we also send your CPF. With Direct checkout the store forwards your card details. With hosted checkout you enter them on the payment page. The order can include the card type, last four digits, authorization code and payment reference. These may also appear in order emails.',
			'payneteasy-payment-gateway'
		))));
	}
});

register_uninstall_hook(__FILE__, 'payneteasy_uninstall_gateway');

add_action('plugins_loaded', 'payneteasy_init_gateway');
add_action('woocommerce_blocks_loaded', 'payneteasy_register_blocks');
add_action('before_woocommerce_init', function(): void {
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__); });

function payneteasy_init_gateway(): void {
	if (!class_exists('WC_Payment_Gateway')) {
		add_action('admin_notices', static function () {
			if (payneteasy_on_plugins_screen())
				echo '<div class="notice notice-warning"><p>'.esc_html__('PaynetEasy requires WooCommerce. Please install and activate it.', 'payneteasy-payment-gateway').'</p></div>';
		});
		return;
	}
	if (class_exists(PAYNETEASY_PLUGIN_CLASS))
		return;

	add_filter('woocommerce_payment_gateways', fn(array $methods) => array_merge($methods, [PAYNETEASY_PLUGIN_CLASS]));

	add_filter('plugin_action_links_'.PAYNETEASY_PLUGIN_BASENAME, [PAYNETEASY_PLUGIN_CLASS, 'hook_plugin_action_links']);
	add_filter('wc_order_statuses', ['Payneteasy_OrderStatusExpander', 'hook_order_statuses']);
	add_filter('woocommerce_register_shop_order_post_statuses', ['Payneteasy_OrderStatusExpander', 'hook_register_custom_statuses']);
	add_filter('woocommerce_order_is_paid_statuses', ['Payneteasy_OrderStatusExpander', 'hook_paid_statuses']);
	add_filter('woocommerce_valid_order_statuses_for_payment_complete', ['Payneteasy_OrderStatusExpander', 'hook_payment_complete_from'], 10, 2);
	add_filter('woocommerce_payment_complete_order_status', ['Payneteasy_OrderStatusExpander', 'hook_payment_complete_to'], 10, 3);
	add_action('woocommerce_order_status_paid', 'wc_downloadable_product_permissions');

	foreach (explode(' ', 'pending on-hold failed authorized') as $from)
		add_action("woocommerce_order_status_{$from}_to_paid", ['Payneteasy_OrderStatusExpander', 'hook_email_paid'], 10, 2);

	if (is_admin()) {
		require_once __DIR__.'/WC_Payneteasy/LogViewer.php';
	}

	class Payneteasy_LockException extends \Exception {}
	# The gateway status answer does not name this order and payment
	class Payneteasy_StatusMismatch extends \Exception {}
	# A card sale request that left and got no usable answer
	class Payneteasy_UnknownResult extends \Exception {}

	// An order whose card sale has no known result yet is not cancelled for an unpaid hold of stock
	add_filter('woocommerce_cancel_unpaid_order', [PAYNETEASY_PLUGIN_CLASS, 'hook_keep_unknown_order'], 10, 2);

	class Payneteasy_Gateway extends WC_Payment_Gateway {
		private $Api, $Cfg, $OrderStatus;
		private bool $sale_answered = false, $sale_saved = false;
		private string $sale_id = '';
		private string $notify_url;

		private const DO_RECHECK_STATUS = 'do_recheck_status';
		private const UNKNOWN_SECONDS = 1800; # how long a card sale without an answer blocks a new sale
		private const TICKER_LIMIT = 60; # about 4 minutes of automatic status checks on the wait page
		private const LOCK_TIMEOUT = 40; # seconds, longer than one gateway request
		private const STATUS_WINDOW_MS = 3000; # one wait page status request per order, one run of a signed notification (the wait page reloads after 4 s)
		private const WINDOW_TTL = 30; # seconds a window mark is kept
		private const NOTIFICATION_TYPES = [ 'sale', 'preauth', 'capture', 'return', 'reversal', 'refund', 'cancel', 'void', 'chargeback' ];

		function __construct() {
			$this->id = PAYNETEASY_PLUGIN_ID;
			$this->icon = apply_filters('woocommerce_payneteasy_icon', PAYNETEASY_PLUGIN_URL.'assets/img/payneteasy.png');
			$this->method_title = __('PaynetEasy online card payment system', 'payneteasy-payment-gateway');
			$this->method_description = __('Allows you to use online card payment system by PaynetEasy with WooCommerce.', 'payneteasy-payment-gateway');
			$this->has_fields = false;
			$this->supports = [
				'products', # avoid potential incompatibility
				'refunds'];

			$this->Api = new PneApi($this->Cfg = $this->init_config());

			$this->OrderStatus = new Payneteasy_OrderStatusHandler();
			$this->form_fields = Payneteasy_SettingsForm::init($this->Cfg);

			add_action("woocommerce_update_options_payment_gateways_{$this->id}", [$this, 'process_admin_options']);
			add_action('admin_enqueue_scripts', [$this, 'hook_enqueue_admin_scripts']);
			add_action('wp_enqueue_scripts', [$this, 'hook_enqueue_checkout_assets']);
			add_action('admin_notices', [$this, 'hook_admin_notice_info']);
			add_action("woocommerce_api_{$this->id}_return", [$this, 'hook_return_handler']);
			add_action("woocommerce_api_{$this->id}_webhook", [$this, 'hook_webhook_handler']);
			add_action("woocommerce_api_{$this->id}_ajax", [$this, 'hook_ajax_handler']);
			add_action('woocommerce_order_status_changed', [$this, 'hook_auto_capture'], 10, 4);
			add_action('woocommerce_email_order_details', [$this, 'hook_email_payment_details'], 10, 4);
		}

		public static function hook_keep_unknown_order($cancel, $order) {
			return $cancel && is_object($order) && method_exists($order, 'get_payment_method') && $order->get_payment_method() == PAYNETEASY_PLUGIN_ID
				&& (int)$order->get_meta('_payneteasy_unknown_until') > time() ? false : $cancel;
		}

		public static function hook_plugin_action_links(array $links): array
			{ return array_merge([ 'settings' => '<a href="'.esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=wc_payneteasy')).'">'.esc_html__('Settings', 'payneteasy-payment-gateway').'</a>' ], $links); }

		public static function test_card(string $how='as array'): array {
			$values = [ '4444 5555 6666 1111', (int)wp_date('Y')+2, 12, 'Test Name' ];

			return $how == 'as array' ? $values : array_combine(explode(' ', 'ccn year month name'), $values);
		}

		public function hook_enqueue_admin_scripts($hook): void {
			global $current_section, $theorder, $post;
			if ('woocommerce_page_wc-settings' === $hook && $current_section === $this->id) {
				wp_enqueue_script('payneteasy_admin_settings', PAYNETEASY_PLUGIN_URL.'assets/js/admin_settings.js', ['jquery','wp-i18n'], PAYNETEASY_PLUGIN_VERSION, true);
				wp_set_script_translations('payneteasy_admin_settings', 'payneteasy-payment-gateway');
				wp_localize_script('payneteasy_admin_settings', 'payneteasyAdminSettings', [ 'field_prefix' => 'woocommerce_wc_payneteasy_' ]);
				wp_enqueue_style('payneteasy_admin_settings', PAYNETEASY_PLUGIN_URL.'assets/css/admin_settings.css', [], PAYNETEASY_PLUGIN_VERSION);
			}

			// Use the order loaded by WooCommerce (HPOS) or the legacy post editor.
			$admin_id = $theorder instanceof \WC_Order ? $theorder->get_id()
				: ($post instanceof \WP_Post && $post->post_type === 'shop_order' ? $post->ID : 0);
			if (($screen = get_current_screen())
					&& $screen->id == \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_screen()
					&& $admin_id && current_user_can('manage_woocommerce') && current_user_can('edit_shop_order', $admin_id)
					&& ($O = wc_get_order($admin_id))) {
				wp_enqueue_script('payneteasy-order-page-script', plugins_url('/assets/js/admin_order.js', __FILE__), ['jquery','wp-i18n','wp-escape-html'], PAYNETEASY_PLUGIN_VERSION, true);
				wp_set_script_translations('payneteasy-order-page-script', 'payneteasy-payment-gateway');

				$is_order_payneteasy = $O->get_payment_method() == $this->id && !in_array($O->get_status(), ['refunded','chargeback','cancelled']);

				wp_localize_script('payneteasy-order-page-script', 'payneteasy_ajax_var', array_merge([
					'nonce' => wp_create_nonce('payneteasy-ajax-nonce'),
					'api_url' => home_url('?wc-api=wc_payneteasy_ajax'),
					'order_id' => $O->get_id(),
					'is_order_payneteasy' => $is_order_payneteasy ],
					$is_order_payneteasy ? [
						'show_capture' => $O->get_status() == 'authorized' && $this->Cfg->IS_CAPTURE_MANUAL,
						'capture_amount' => $O->get_total(),
						'paynet_order_id' => $this->paynet_id($O) ] : []));
			}

			if ($screen && in_array($screen->id, [\Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_screen(), 'edit-shop_order'], true)) {
				wp_enqueue_style('payneteasy-admin-order', PAYNETEASY_PLUGIN_URL.'assets/css/admin_order.css', [], PAYNETEASY_PLUGIN_VERSION);
			}
		}

		public function hook_enqueue_checkout_assets(): void {
			if (is_checkout()) {
				wp_enqueue_style('payneteasy-checkout', PAYNETEASY_PLUGIN_URL.'assets/css/checkout.css', [], PAYNETEASY_PLUGIN_VERSION);
				wp_enqueue_script('payneteasy-checkout', PAYNETEASY_PLUGIN_URL.'assets/js/checkout.js', ['jquery'], PAYNETEASY_PLUGIN_VERSION, true);
				wp_localize_script('payneteasy-checkout', 'payneteasyCheckoutSettings', [
					'currentMonth' => wp_date('Ym'),
					'box' => "#wc-{$this->id}-cc-form",
					'row' => '.form-row',
					'invalid' => 'woocommerce-invalid',
					'submit' => [ [ 'form.checkout', "checkout_place_order_{$this->id}" ], [ '#order_review', 'click', '#place_order' ] ] ]);
			}
		}

		public function hook_admin_notice_info(): void {
			if (!current_user_can('manage_woocommerce') || !($screen = get_current_screen())
					|| $screen->id !== \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_screen())
				return;
			$key = 'payneteasy_notice_'.get_current_user_id();
			if ($message = get_transient($key)) {
				delete_transient($key);
				echo '<div class="notice notice-success"><p>'.esc_html($message).'</p></div>';
			}
		}

		public function hook_ajax_handler(): void {
			try {
				if (!isset($_POST['nonce']) || !is_string($_POST['nonce'])
						|| !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'payneteasy-ajax-nonce')
						|| !current_user_can('manage_woocommerce'))
					throw new \Exception('Invalid call.');

				$action = isset($_POST['action']) && is_string($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
				$order_id = isset($_POST['order_id']) && is_string($_POST['order_id']) ? sanitize_text_field(wp_unslash($_POST['order_id'])) : '';
				if (!in_array($action, ['check_status', 'capture'], true) || !ctype_digit($order_id)
						|| !current_user_can('edit_shop_order', (int)$order_id))
					throw new \Exception('Invalid action or order.');
				$O = $this->order($order_id);

				// Only orders paid with this payment method
				if ($O->get_payment_method() != $this->id)
					throw new \Exception('Payment method is not "Payneteasy Payment System".');

				// One action on the order at a time (double click, two tabs)
				$this->lock_order($O->get_id());
				$O = $this->order($O->get_id());
				if ($O->get_payment_method() !== $this->id)
					throw new \Exception('Order payment method changed.');

				switch ($action) {
					case 'check_status':
						if (($before = $O->get_status()) != ($after = $this->OrderStatus->set($O, $this->check_PaymentStatus($O), true, true))) {
							/* translators: 1: previous status, 2: new status. */
							$O->add_order_note(sprintf(__('Manual "Check status" changed order status from %1$s to %2$s.', 'payneteasy-payment-gateway'), $before, $after));
							self::admin_notice(__('Order status updated.', 'payneteasy-payment-gateway'));
						}
						else
							throw new \Exception('Order status not changed.', -1);

						break;

					case 'capture':
						$amount = isset($_POST['amount']) && is_string($_POST['amount']) ? sanitize_text_field(wp_unslash($_POST['amount'])) : '';
						if (!$this->Cfg->IS_CAPTURE_MANUAL || $O->get_status() !== 'authorized'
								|| !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $amount))
							throw new \Exception('Invalid capture.');
						if ($this->process_capture($O, (float)$amount))
							self::admin_notice('paid' == $this->order($O->get_id())->get_status() ? __('Capture completed.', 'payneteasy-payment-gateway') : __('Capture sent, see the order notes for its result.', 'payneteasy-payment-gateway'));
						else
							throw new \Exception('Capture failed.');

						break;
				}

				wp_send_json([ 'success' => true ]); # page reloaded
			}
			catch (\Throwable $e) {
				if ($e instanceof PneException)
					$this->order_exception_note($O, $e);

				$clause = -1 == $e->getCode() ? 'info_text' : 'error_text';
				if (!($e instanceof \Exception))
					PneApi::log_error('ajax: '.get_class($e)); # the details are in the log, not in the answer

				wp_send_json([ 'success' => false, $clause => $clause === 'info_text'
					? __('Order status not changed.', 'payneteasy-payment-gateway') : __('The operation failed. Check the order notes and payment settings.', 'payneteasy-payment-gateway') ]);
			}
		}

		public function hook_return_handler(): void {
			try {
				$order_id = Query::number('orderId');
				$key = Query::text('key') ?? '';

				// The key is checked before the lock: a request with a wrong key does not wait.
				// An unknown order, a refund record and a wrong key get the same answer.
				$Known = $order_id ? wc_get_order($order_id) : false;
				if (!($Known instanceof \WC_Order) || $key === '' || !hash_equals($Known->get_order_key(), $key))
					throw new \Exception('Bad return request'); # a plain exception: answered 400 with the neutral text

				// Lock, then read the order again: the webhook may be changing it right now
				$this->lock_order($order_id);
				$O = $this->order($order_id);

				// Only orders paid with this payment method
				if ($O->get_payment_method() != $this->id)
					throw new \Exception('Payment method is not "Payneteasy Payment System".');

				$n = Query::number('n');

				// At most one gateway status request per order in STATUS_WINDOW_MS for the wait page. Inside the
				// window the order is answered as it is: a waiting order gets the wait page, any other the order page.
				// The window is claimed under the order lock before the request; a failed request also counts.
				$window = 'payneteasy_o_'.$order_id;
				$now = (int)round(microtime(true) * 1000);
				$asked = get_transient($window);
				if (is_numeric($asked) && $now - (int)$asked >= 0 && $now - (int)$asked < self::STATUS_WINDOW_MS) {
					if (!$this->OrderStatus->is_awaiting($O)) {
						wp_safe_redirect($O->get_checkout_order_received_url());
						exit;
					}
					Redirect::challenge($O, '', '', $this->return_url($O), $n, self::TICKER_LIMIT);
				}
				set_transient($window, $now, self::WINDOW_TTL);

				$this->OrderStatus->set($O, $Pr = $this->check_PaymentStatus($O));

				if (!$Pr->is_processing()) {
					wp_safe_redirect($O->get_checkout_order_received_url());
					exit;
				}

				Redirect::challenge($O, (string)$Pr->redirect_to, (string)$Pr->html, $this->return_url($O), $n, self::TICKER_LIMIT);
			}
			catch (\Throwable $e) {
				if ($e instanceof PneException && isset($O))
					$this->order_exception_note($O, $e);
				elseif (!($e instanceof \Exception))
					PneApi::log_error('return: '.get_class($e));

				// A bad request (wrong key, unknown order) is not a server error
				wp_die(esc_html(__('The payment status could not be checked now. Please try again in a minute.', 'payneteasy-payment-gateway')), '',
					[ 'response' => !($e instanceof \Exception) || $e instanceof PneException || $e instanceof Payneteasy_LockException ? 200 : 400 ]);
			}
		}

		public function hook_webhook_handler(): void {
			// Server callbacks use the gateway signature, not a browser session nonce.
			$in = Query::notification();
			if ($in === null) {
				status_header(400);
				exit('error');
			}
			[ $order_id, $paynet_id, $type, $status ] = [ $in['client_orderid'], $in['orderid'], $in['type'], $in['status'] ];

			try {
				if (!preg_match('/^[1-9][0-9]{0,18}$/D', $order_id) || !preg_match('/^[1-9][0-9]{0,18}$/D', $paynet_id)
						|| $status === '' || !$this->Api->verify_callback_signature($in)) {
					status_header(400); # not sent by the gateway
					throw new \Exception('Invalid callback signature.');
				}

				$verified = true;

				// An order this shop does not have: not a notification for this shop
				if (!ctype_digit((string)$order_id) || !wc_get_order((int)$order_id)) {
					status_header(400);
					throw new \Exception('Order not found.');
				}

				// Lock first, then read the order: the customer return may be changing it right now
				$this->lock_order($order_id);

				// The same signed notification runs at most once in STATUS_WINDOW_MS: a repeat waits for the lock,
				// then is answered "retry later" without a gateway request. The window is claimed under the order lock,
				// even when this run ends with an error (the gateway repeats a notification later than that).
				// The signature does not cover the type: a known type is part of the key (a capture after a preauth
				// with the same status is another notification), any other type shares one key
				$window = 'payneteasy_n_'.md5((in_array($type, self::NOTIFICATION_TYPES, true) ? $type : '').'|'.$in['control']);
				$now = (int)round(microtime(true) * 1000);
				$seen = get_transient($window);
				if (is_numeric($seen) && $now - (int)$seen >= 0 && $now - (int)$seen < self::STATUS_WINDOW_MS) {
					PneApi::log_info("$type/$status orderid=$paynet_id client_orderid=$order_id: the same notification within 3 seconds, repeated");
					status_header(503);
					header('Retry-After: 3');
					die('error');
				}
				set_transient($window, $now, self::WINDOW_TTL);

				if (($O = $this->order($order_id))->get_payment_method() != $this->id) {
					// The customer switched the order to another payment method after a payment attempt of this
					// module: a result of that attempt is told to the merchant, the order itself is not changed
					if ($this->note_switched_order($O, (string)$paynet_id)) {
						PneApi::log_info("$type/$status orderid=$paynet_id client_orderid=$order_id: the order has another payment method, merchant note");
						exit('ok');
					}
					status_header(400); # not a payment of this module for the order
					throw new \Exception('Payment method is not "Payneteasy Payment System".');
				}

				$current_id = $this->paynet_id($O);
				$unknown = (int)$O->get_meta('_payneteasy_unknown_until') > 0;

				// A notification about another payment of the order is checked even when the
				// order already has the status it reports (e.g. one more approved payment of a paid order)
				if (!$this->OrderStatus->is($O, "$type/$status") || ($current_id !== '' && $current_id !== (string)$paynet_id) || $unknown) {
					$Pr = $this->check_PaymentStatus($O, $paynet_id);

					// The notification reports a final result: while the gateway status of the payment is not final
					// yet, the order is not changed and the gateway repeats the notification
					if (in_array((string)$status, [ 'approved', 'declined', 'filtered', 'error' ], true)
							&& !in_array((string)$Pr->status, [ 'approved', 'declined', 'filtered', 'error' ], true)) {
						PneApi::log_info("$type/$status orderid=$paynet_id client_orderid=$order_id: the gateway status is not final yet, repeated");
						status_header(503);
						header('Retry-After: 60');
						die('error');
					}

					// The gateway has confirmed a result of a payment of this order that the order did not know: it is
					// the card sale that got no answer, the wait for it is over (a result of an older known attempt is not)
					$known = array_merge([ (string)$O->get_meta('_payneteasy_attempt'), $current_id,
						(string)(((array)($O->get_meta('_payneteasy_form') ?: []))['id'] ?? '') ],
						array_map('strval', (array)($O->get_meta('_payneteasy_extra_payments') ?: [])));
					if ($unknown && !$Pr->is_processing() && !in_array((string)$paynet_id, $known, true)) {
						$O->delete_meta_data('_payneteasy_unknown_until');
						$O->save();
					}

					// Another payment attempt of this order: it may only complete the payment.
					if ($current_id !== '' && $current_id !== (string)$paynet_id
							&& !(in_array($this->OrderStatus->action($Pr), [ 'paid', 'authorized' ], true) && $this->OrderStatus->is_awaiting($O))) {
						// One more approved payment of an order that is already paid: tell the merchant once per transaction
						if (in_array($this->OrderStatus->action($Pr), [ 'paid', 'authorized' ], true)
								&& !in_array($paynet_id, $noted = (array)($O->get_meta('_payneteasy_extra_payments') ?: []), true)) {
							/* translators: 1: additional transaction ID, 2: current transaction ID. */
							$O->add_order_note(sprintf(__('Gateway approved one more payment %1$s of this order (current payment: %2$s). Check the order and refund the payment if needed.', 'payneteasy-payment-gateway'), $paynet_id, $current_id));
							$O->update_meta_data('_payneteasy_extra_payments', array_merge($noted, [ $paynet_id ]));
							$O->save();
						}

						PneApi::log_info("$type/$status orderid=$paynet_id client_orderid=$order_id: not the current payment, order not changed");
						exit('ok');
					}

					if ($current_id !== (string)$paynet_id) {
						$O->set_transaction_id($paynet_id);
						// The result of a card sale that got no answer has come
						$O->delete_meta_data('_payneteasy_unknown_until');
						$O->save();
					}

					$this->OrderStatus->set($O, $Pr, false);
				}

				PneApi::log_info("$type/$status orderid=$paynet_id client_orderid=$order_id");

				exit('ok');
			}
			catch (\Throwable $e) {
				if ($e instanceof PneTransportException || !($e instanceof \Exception))
					status_header(500); # the gateway repeats the notification
				elseif ($e instanceof Payneteasy_LockException || $e instanceof Payneteasy_StatusMismatch)
					status_header(503); # the gateway repeats the notification (the status answer did not name this payment)
				elseif ($e instanceof PneException) {
					// The gateway did not give the status now: the notification is repeated
					status_header(503);

					if (isset($O))
						$this->order_exception_note($O, $e);
				}
				elseif (!empty($verified) && 200 === http_response_code())
					status_header(503); # a signed notification the shop could not process (e.g. the order was not saved): repeated

				PneApi::log_error("$type/$status orderid=$paynet_id client_orderid=$order_id: ".get_class($e));

				die('error'); # the gateway needs no text
			}
		}

		/**
		 * A signed notification about a payment attempt of this module for an order that has another payment method
		 * now. TRUE when the notification is handled: an approved payment gets one private note for the merchant (the
		 * order is not changed), another final result changes nothing. FALSE when the payment is not an attempt of this
		 * order. A status that is not final yet, an answer that does not name the payment or a note that could not be
		 * written end the request with an error, so the gateway repeats it; a failed status request throws (the gateway
		 * repeats it too).
		 */
		private function note_switched_order(object $O, string $paynet_id): bool {
			$attempts = [ (string)$O->get_meta('_payneteasy_attempt'), (string)(((array)($O->get_meta('_payneteasy_form') ?: []))['id'] ?? '') ];
			if (!preg_match('/^[1-9][0-9]{0,18}$/', $paynet_id) || !in_array($paynet_id, $attempts, true))
				return false;

			// The merchant was told about this payment already: nothing to ask the gateway
			$noted = array_map('strval', (array)($O->get_meta('_payneteasy_switched_noted') ?: []));
			if (in_array($paynet_id, $noted, true))
				return true;

			try {
				$Pr = $this->check_PaymentStatus($O, $paynet_id);
			}
			catch (PneException $e) {
				throw $e;
			}
			catch (\Exception $e) {
				// The answer does not name this payment: its result is not known, the gateway repeats the notification
				status_header(503);
				die('error');
			}

			// Only a final status ends the notification; any other one (processing, unknown) is repeated
			if (!in_array((string)$Pr->status, [ 'approved', 'declined', 'filtered', 'error' ], true)) {
				status_header(503);
				die('error');
			}

			// Any approved operation except a return of the money (refund, chargeback, cancel) may have taken money
			if ('approved' === (string)$Pr->status
					&& !in_array(strtolower(trim((string)$Pr->transaction_type)), [ 'reversal', 'chargeback', 'cancel', 'void' ], true)) {
				/* translators: %s: payment ID. */
				if (!$O->add_order_note(sprintf(__('Gateway approved the card payment %s of this order after the order was switched to another payment method. This notification did not change the order: check the order and refund the payment (or cancel the authorization) if needed.', 'payneteasy-payment-gateway'), $paynet_id))) {
					// The merchant was not told: the gateway repeats the notification
					status_header(503);
					die('error');
				}
				$O->update_meta_data('_payneteasy_switched_noted', array_merge($noted, [ $paynet_id ]));
				$O->save();
			}

			return true;
		}

		public function hook_auto_capture($order_id, $status_from, $status_to, $order): void {
			// An authorized order moved on by hand without a capture: no money is taken
			if ($order->get_payment_method() == $this->id && 'authorized' == $status_from && in_array($status_to, [ 'processing', 'completed' ], true)
					&& (!$this->Cfg->IS_PREAUTH || $this->Cfg->IS_CAPTURE_MANUAL)) {
				$order->add_order_note(__('The order was moved from "Authorized" without a capture: the payment is not taken. Move the order back to "Authorized" and make the capture on it.', 'payneteasy-payment-gateway'));
				return;
			}

			if ($order->get_payment_method() != $this->id || !$this->Cfg->IS_PREAUTH || $this->Cfg->IS_CAPTURE_MANUAL
					|| $status_from != 'authorized' || !in_array($status_to, [ is_admin() ? 'paid' : '', 'processing', 'completed' ]))
				return;

			// The status chosen by the merchant is kept when the capture is made; an order
			// whose capture is not made or not known is held for a check
			$this->process_capture($order, null, $status_to);
		}

		public function hook_email_payment_details($order, $sent_to_admin, $plain_text, $email): void {
			if ($plain_text
					|| !($order instanceof \WC_Order)
					|| $this->id != $order->get_payment_method()
					|| !($details = $order->get_meta('_payneteasy_payment_details')))
				return;

			$country_code = strstr($cc = (string)get_option('woocommerce_default_country'), ':', true) ?: $cc;

			$rows = array_filter([
				__('Card type', 'payneteasy-payment-gateway') => $details['card_type'] ?? null,
				__('Merchant Name', 'payneteasy-payment-gateway') => get_bloginfo('name'),
				__('Merchant Country', 'payneteasy-payment-gateway') => WC()->countries->countries[$country_code] ?? '',
				__('Authorization code', 'payneteasy-payment-gateway') => $details['approval_code'] ?? null,
				__('Customer service contact', 'payneteasy-payment-gateway') => get_option('woocommerce_email_from_address'),
				__('Retrieval Reference Number', 'payneteasy-payment-gateway') => $details['rrn'] ?? null,
				__('Card number, the final 4 digits', 'payneteasy-payment-gateway') => $details['card_last4'] ?? null ]);

			$links = array_filter([
				__('Refund and returns policy', 'payneteasy-payment-gateway') => 'publish' == get_post_status($page_id = wc_get_page_id('refund_returns')) ? get_permalink($page_id) : null,
				__('Merchant online address', 'payneteasy-payment-gateway') => home_url() ]);

			echo '<h3>'.esc_html__('Payment details', 'payneteasy-payment-gateway').'</h3><ul>';
			foreach ($rows as $name => $value)
				echo '<li><b>'.esc_html($name).'</b>: '.esc_html($value).'</li>';
			foreach ($links as $name => $url)
				echo '<li><b>'.esc_html($name).'</b>: <a href="'.esc_url($url).'">'.esc_html($url).'</a></li>';
			echo '</ul>';
		}

		// Card data is entered on the shop page in the direct mode: only over https
		// A method with empty gateway settings cannot take a payment: it is not shown
		public function is_available(): bool {
			return parent::is_available() && Checkout::available($this->Cfg);
		}

		public function payment_fields(): void
			{ Payneteasy_CheckoutForm::show($this->id, $this->description, $this->Cfg); }

		public function validate_fields(): bool {
			$errors = Checkout::errors($this->Cfg, $this->get_post_data());
			foreach ($errors as $error)
				wc_add_notice(esc_html($error), 'error');
			return !$errors;
		}

		// The control key field is shown empty: the stored value is not sent to the browser
		// (decided when the page is shown: a key saved by this request counts as stored)
		public function generate_password_html($key, $data) {
			$attrs = (array)($data['custom_attributes'] ?? []);
			$attrs['autocomplete'] = 'new-password'; # not a sign-in form: the browser must not fill in a saved password
			if ('' !== trim((string)$this->get_option($key))) {
				unset($attrs['required']);
				$attrs['data-payneteasy-stored'] = '1';
			}
			$data['custom_attributes'] = $attrs;

			return preg_replace('/(<input\b[^>]*\btype="password"[^>]*\bvalue=")[^"]*(")/', '$1$2', parent::generate_password_html($key, $data), 1);
		}

		// An empty control key field keeps the stored key
		public function validate_password_field($k, $v) {
			if ('' === trim((string)wp_unslash($v ?? '')) && '' !== trim((string)($this->settings[$k] ?? '')))
				return $this->settings[$k];

			return $this->validate_text_field($k, $v);
		}

		public function validate_text_field($k, $v) {
			// The mode of this save, not the one loaded before it
			$live = isset($this->get_post_data()[$this->get_field_key('IS_LIVE')]);

			if ($k === 'notify_url' && $v !== '' && (wp_parse_url((string)$v, PHP_URL_SCHEME) !== 'https' || !wp_http_validate_url((string)$v))) {
				WC_Admin_Settings::add_error(__('Enter a valid HTTPS notification URL.', 'payneteasy-payment-gateway'));
				return $this->settings[$k] ?? '';
			}
			if ($error = $this->Cfg->value_error($k, (string)$v, $live)) {
				WC_Admin_Settings::add_error($error);
				return $this->settings[$k] ?? '';
			}

			return wc_clean(wp_unslash($v ?? ''));
		}

		public function process_payment($order_id): array {
			if ($this->enabled !== 'yes' || !Checkout::available($this->Cfg))
				return $this->payment_failure(__('This payment method is not available.', 'payneteasy-payment-gateway'));
			if (!$this->validate_fields())
				return [ 'result' => 'failure' ];
			// The state of a sale of this call only
			[ $this->sale_answered, $this->sale_saved, $this->sale_id ] = [ false, false, '' ];

			try {
				if (($O = $this->order($order_id))->get_payment_method() != $this->id)
					throw new \Exception('Payment method is not "Payneteasy Payment System".');

				// A repeated submit (double click, two tabs) waits for the first one and does
				// not start a second sale while the payment of the order is open
				$this->lock_order($order_id);
				$O = $this->order($order_id);

				// A card sale of this order got no answer a short time ago: it may have been
				// made, so no new sale is sent until its result comes or the wait is over
				// The gateway is asked for that sale by the order number first: a sale found
				// there becomes the attempt of the order and is checked below
				if (($until = (int)$O->get_meta('_payneteasy_unknown_until')) > 0
						&& !$this->lookup_lost_sale($O, $until - self::UNKNOWN_SECONDS)) {
					if (time() < $until)
						return $this->payment_failure(__('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.', 'payneteasy-payment-gateway'));

					$O->delete_meta_data('_payneteasy_unknown_until');
					$O->add_order_note(__('The result of the earlier card payment attempt was not received. Check the PaynetEasy account before this order is paid again.', 'payneteasy-payment-gateway'));
					$O->save();
				}

				if ($this->paynet_id($O) !== '' && !in_array($O->get_status(), [ 'pending', 'failed' ], true))
					return [ 'result' => 'success', 'redirect' => $this->return_url($O) ];

				// The order has a payment attempt of this module: a new sale starts only when that
				// attempt has failed. The transaction id may be of another payment method the customer
				// tried first; orders of older versions have no mark, their gateway ids are numbers.
				// The attempt of this module is checked even if another method has written the
				// transaction id since then.
				$attempt = (string)$O->get_meta('_payneteasy_attempt');
				if ($attempt === '')
					$attempt = (string)(((array)($O->get_meta('_payneteasy_form') ?: []))['id'] ?? '');
				$legacy = false;
				if ($attempt === '' && ctype_digit($this->paynet_id($O)))
					[ $attempt, $legacy ] = [ $this->paynet_id($O), true ];

				if ($attempt !== '') {
					try {
						$Pr = $this->check_PaymentStatus($O, $attempt);
					}
					catch (PneTransportException $e) {
						// The gateway did not answer: nothing is known about the attempt now,
						// no second sale is sent and the order is not changed
						$this->order_exception_note($O, $e);

						return $this->payment_failure(__('The payment status could not be checked now. Please try again in a minute.', 'payneteasy-payment-gateway'));
					}
					catch (\Exception $e) {
						// An error answer to the request, an answer of another type or one that does not
						// name this order and payment says nothing about the attempt: it may still be
						// paid, so no second sale is sent and the order is not changed. (A payment the
						// gateway does not know comes as a status-response with the status "error".)
						if ($e instanceof PneException)
							$this->order_exception_note($O, $e);
						// A transaction id of an order of an older version that the gateway does not know as a payment of
						// this order may be of another payment method: the merchant is told once how to free the order
						if ($legacy && $e instanceof Payneteasy_StatusMismatch) {
							if ($O->get_meta('_payneteasy_legacy_noted') !== $attempt) {
								/* translators: %s: transaction ID. */
								$O->add_order_note(sprintf(__('No new payment was started: the transaction id %s of this order is not a PaynetEasy payment of this order. If it belongs to another payment method and the order is not paid, remove the transaction id of the order to allow a PaynetEasy payment.', 'payneteasy-payment-gateway'), $attempt));
								$O->update_meta_data('_payneteasy_legacy_noted', $attempt);
								$O->save();
							}
						}
						else {
							PneApi::log_error("attempt check $order_id: ".get_class($e));
							/* translators: 1: transaction ID, 2: what went wrong. */
							$O->add_order_note(sprintf(__('No new payment was started: the status of the earlier payment attempt %1$s could not be checked (%2$s). Check the PaynetEasy account before this order is paid again.', 'payneteasy-payment-gateway'), $attempt, self::error_text($e)));
						}

						return $this->payment_failure(__('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.', 'payneteasy-payment-gateway'));
					}

					// The gateway named the attempt: it is the payment of the order again (another
					// method may have written its own id meanwhile)
					if ($attempt !== $this->paynet_id($O)) {
						$O->set_transaction_id($attempt);
						$O->save();
					}

					if (in_array($this->OrderStatus->action($Pr), [ 'paid', 'authorized' ], true)) {
						$this->OrderStatus->set($O, $Pr);

						return [ 'result' => 'success', 'redirect' => $this->return_url($O) ];
					}

					if ($Pr->is_processing()) {
						// The payment form of the attempt is opened again for the same amount
						$form = (array)($O->get_meta('_payneteasy_form') ?: []);

						if (!$this->Cfg->IS_FORM)
							return [ 'result' => 'success', 'redirect' => $this->return_url($O) ];

						if (($form['id'] ?? '') === $attempt && ($form['amount'] ?? '') === (string)$O->get_total()
								&& ($form['currency'] ?? '') === $O->get_currency() && Redirect::valid((string)($form['url'] ?? '')))
							return [ 'result' => 'success', 'redirect' => $form['url'] ];

						// The attempt is still open and its form can not be shown again (the order
						// was changed): no second payable sale while it may still be paid
						return $this->payment_failure(__('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.', 'payneteasy-payment-gateway'));
					}

					// Only a final refusal of the attempt lets a new sale start: any other status
					// (unknown, an approval for another amount) may mean the money was taken
					elseif (!in_array((string)$Pr->status, [ 'declined', 'filtered', 'error' ], true)) {
						$this->OrderStatus->set($O, $Pr);

						return $this->payment_failure(__('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.', 'payneteasy-payment-gateway'));
					}
				}

				$sale = $this->make_sale($O);
				if ($this->Cfg->IS_FORM && empty($sale['redirect-url'])) {
					$O->add_order_note(__('Payment form URL missing or not approved. Check the provider’s payment hosts and the existing transaction before requesting another payment.', 'payneteasy-payment-gateway'));
					return $this->payment_failure(__('The payment form could not be opened. Contact the store before trying again.', 'payneteasy-payment-gateway'));
				}

				return [ 'result' => 'success', 'redirect' => $sale['redirect-url'] ?? $this->return_url($O) ];
			}
			catch (Payneteasy_LockException $e) {
				// Another request works with the order: nothing is changed here
				return $this->payment_failure(__('The payment status could not be checked now. Please try again in a minute.', 'payneteasy-payment-gateway'));
			}
			catch (\Throwable $e) {
				if (!isset($O) || !($O instanceof \WC_Order)) {
					wc_add_notice(esc_html(__('The payment could not be started. Please try again later or choose another payment method.', 'payneteasy-payment-gateway')), 'error');
					return [ 'result' => 'failure' ];
				}

				if ($e instanceof PneException)
					$this->order_exception_note($O, $e);
				elseif (!($e instanceof \Exception))
					PneApi::log_error('process_payment: '.get_class($e));

				// The card sale was sent and got no answer (or no usable one, or the shop failed after the answer before
				// the attempt was saved): the card may have been charged. A saved attempt is checked as usual by its id.
				if (!$this->Cfg->IS_FORM && (($e instanceof PneTransportException && $e->request_left)
						|| $e instanceof Payneteasy_UnknownResult || ($this->sale_answered && !$this->sale_saved))) {
					// The gateway named the sale but the order was not saved: the attempt is saved again and checked
					// by its id later; only a sale without a known id gets the "unknown" mark
					if ($this->sale_id === '' || (string)$O->get_meta('_payneteasy_attempt') !== $this->sale_id)
						$O->update_meta_data('_payneteasy_unknown_until', time() + self::UNKNOWN_SECONDS);
					$O->add_order_note(__('No answer from the gateway to the card payment request: the payment may have been made. Check it in the PaynetEasy account.', 'payneteasy-payment-gateway'));
					$O->save();

					return $this->payment_failure(__('The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.', 'payneteasy-payment-gateway'));
				}

				// The order is read again: only an order that waits for its payment becomes failed
				try {
					$O = $this->order($O->get_id());
					if ($this->OrderStatus->is_awaiting($O))
						$O->update_status('failed', __('The payment could not be completed.', 'payneteasy-payment-gateway'));
				}
				catch (\Throwable $ignored) {}

				return $this->payment_failure(__('The payment could not be started. Please try again later or choose another payment method.', 'payneteasy-payment-gateway'));
			}
		}

		private function payment_failure(string $text): array {
			wc_add_notice(esc_html($text), 'error');

			return [ 'result' => 'failure' ];
		}

		public function process_refund($order_id, $amount = null, $reason = '') {
			try {
				$O = $this->order($order_id);

				// One refund of the order at a time; the order is read again under the lock
				$this->lock_order($order_id);
				$O = $this->order($order_id);

				// The refund being made goes through the gateway (WooCommerce removes it if this fails)
				$this->OrderStatus->mark_gateway_refund($O, $amount);

				$response = $this->Api->return([
					'amount' => $amount ?? $O->get_total(),
					'comment' => $reason ?: 'Order cancel',
					'orderid' => $this->paynet_id($O),
					'currency' => $O->get_currency(),
					'client_orderid' => $order_id ]);

				// The gateway has only accepted the request: wait briefly for the result
				// of this refund (by its serial number)
				if (($serial = trim((string)($response['serial-number'] ?? ''))) !== '') {
					for ($i = 0; $i < 5; $i++) {
						try {
							$state = $this->Api->status([ 'client_orderid' => $order_id, 'orderid' => $this->paynet_id($O), 'by-request-sn' => $serial ]);
						}
						catch (\Throwable $e) {
							if (!($e instanceof PneException))
								PneApi::log_error('refund recheck: '.get_class($e));
							break; # no usable answer: the refund is recorded, the notification corrects it
						}

						if (trim((string)($state['by-request-sn'] ?? '')) === $serial && 'reversal' === trim((string)($state['transaction-type'] ?? ''))) {
							if ('approved' === ($state['status'] ?? ''))
								return true;

							if (in_array($state['status'] ?? '', [ 'declined', 'filtered', 'error' ], true))
								/* translators: %s: refund status. */
								return new \WP_Error('payneteasy_refund', sprintf(__('Gateway declined the refund: %s', 'payneteasy-payment-gateway'), esc_html((string)$state['status'])));
						}

						sleep(1);
					}

					/* translators: %s: refund amount and currency. */
					$O->add_order_note(sprintf(__('Refund of %s accepted by the gateway, its result is not known yet. The refund is recorded; a later gateway answer corrects it.', 'payneteasy-payment-gateway'), ($amount ?? $O->get_total()).' '.$O->get_currency()));
				}

				return true;
			}
			catch (\Throwable $e) {
				if (!isset($O) || !($O instanceof \WC_Order))
					return new \WP_Error('payneteasy_refund', __('The refund could not be sent.', 'payneteasy-payment-gateway'));

				if ($e instanceof PneException)
					$this->order_exception_note($O, $e);

				// The request was sent and got no answer: the gateway may have made the refund.
				// Its status is asked again: done, or not known.
				if ($e instanceof PneTransportException && $e->request_left) {
					for ($i = 0; $i < 5; $i++) {
						try {
							$Pr = $this->check_PaymentStatus($O);

							if ('reversal/approved' == "$Pr" && $this->OrderStatus->is_refund_total($O, $Pr))
								return true;
						}
						catch (\Throwable $ignored) {}

						sleep(1);
					}

					/* translators: %s: refund amount and currency. */
					$O->add_order_note(sprintf(__('The result of the refund of %s is not known: the gateway did not answer. Check the PaynetEasy account before refunding again.', 'payneteasy-payment-gateway'), ($amount ?? $O->get_total()).' '.$O->get_currency()));

					return new \WP_Error('payneteasy_refund', __('The result of the refund is not known: the gateway did not answer. Check the PaynetEasy account before refunding again.', 'payneteasy-payment-gateway'));
				}

				return new \WP_Error('payneteasy_refund', __('The refund could not be sent.', 'payneteasy-payment-gateway'));
			}
		}

		private function process_capture(object $O, ?float $amount = null, string $keep_status = ''): bool {
			try {
				// One capture of the order at a time; the order is read again under the lock
				$this->lock_order($O->get_id());
				$O = $this->order($O->get_id());

				$data = [ 'client_orderid' => $O->get_id(), 'orderid' => $this->paynet_id($O) ];

				// The amount of a capture: more than zero, not more than the order total, in cents
				if (isset($amount)) {
					$amount = round($amount, 2);

					if ($amount < 0.01 || (int)round($amount * 100) > (int)round((float)$O->get_total() * 100)) {
						/* translators: 1: requested amount, 2: order total with currency. */
						$O->add_order_note(sprintf(__('Capture amount %1$s is not allowed: it must be more than zero and not more than the order total %2$s.', 'payneteasy-payment-gateway'), number_format($amount, 2, '.', ''), self::amount_text($O->get_total(), $O->get_currency())));

						return false;
					}

					$data += [ 'amount' => number_format($amount, 2, '.', ''), 'currency' => $O->get_currency() ];
				}

				$this->Api->capture($data);

				// The gateway has only accepted the request: the order is paid once
				// the capture itself is approved. Wait briefly for its result.
				$Pr = $this->check_PaymentStatus($O);

				for ($i = 0; $i < 4 && $Pr->is_processing(); $i++) {
					sleep(1);
					$Pr = $this->check_PaymentStatus($O);
				}

				if ('capture/approved' == "$Pr" && !$this->OrderStatus->is_captured_in_full($O, $Pr)) {
					/* translators: 1: captured amount, 2: expected total. */
					$O->add_order_note(sprintf(__('Captured amount %1$s does not match the order total %2$s.', 'payneteasy-payment-gateway'), trim($Pr->amount.' '.$Pr->currency), $O->get_total().' '.$O->get_currency()));
					$O->update_status('on-hold');

					return true;
				}

				if ('capture/approved' == "$Pr" && $keep_status !== '') {
					// The merchant moved the order on: the status is kept, the payment is recorded
					$O->add_order_note(__('Payment captured successfully.', 'payneteasy-payment-gateway'));
					if ('paid' === $keep_status)
						$O->payment_complete();
					elseif (!$O->get_date_paid()) {
						$O->set_date_paid(time());
						$O->save();
					}

					return true;
				}

				if ('capture/approved' == "$Pr") {
					$O->update_status('paid', isset($amount)
						/* translators: %s: amount and currency. */
						? sprintf(__('Payment captured successfully: %s.', 'payneteasy-payment-gateway'), self::amount_text($amount, $O->get_currency()))
						: __('Payment captured successfully.', 'payneteasy-payment-gateway'));
					$O->payment_complete();

					return true;
				}

				if ('capture' == $Pr->transaction_type && !$Pr->is_processing()) {
					// The order moved on by the merchant is not paid: it is held for a check
					if ($keep_status !== '')
						/* translators: %s: payment status. */
						$O->update_status('on-hold', sprintf(__('Gateway declined the capture: %s', 'payneteasy-payment-gateway'), "$Pr"));
					else
						/* translators: %s: payment status. */
						$O->add_order_note(sprintf(__('Gateway declined the capture: %s', 'payneteasy-payment-gateway'), "$Pr"));

					return false;
				}

				// No result yet: the gateway notification completes the order. An order the
				// merchant has moved on is held until the capture is known to be made.
				if ($keep_status !== '')
					$O->update_status('on-hold', __('Capture sent to the gateway, its result is not known yet.', 'payneteasy-payment-gateway'));
				else
					$O->add_order_note(__('Capture sent to the gateway, its result is not known yet.', 'payneteasy-payment-gateway'));

				return true;
			}
			catch (\Throwable $e) {
				if ($keep_status === '') {
					if (!($e instanceof PneException) && !($e instanceof Payneteasy_LockException)) {
						PneApi::log_error('capture '.$O->get_id().': '.get_class($e));
						/* translators: %s: what went wrong. */
						$O->add_order_note(sprintf(__('The capture could not be completed, check the payment: %s.', 'payneteasy-payment-gateway'), self::error_text($e)));
					}

					return $e instanceof PneException && 'paid' == $this->order_exception_note($O, $e, self::DO_RECHECK_STATUS);
				}

				// The order was moved on by the merchant: what the gateway says now decides
				if ($e instanceof PneException)
					$this->order_exception_note($O, $e);

				try {
					$Pr = $e instanceof Payneteasy_LockException ? null : $this->check_PaymentStatus($O);
				}
				catch (\Throwable $ignored) {
					$Pr = null;
				}

				if ($Pr && 'capture/approved' == "$Pr" && $this->OrderStatus->is_captured_in_full($O, $Pr)) {
					$O->add_order_note(__('Payment captured successfully.', 'payneteasy-payment-gateway'));
					if ('paid' === $keep_status)
						$O->payment_complete();
					elseif (!$O->get_date_paid()) {
						$O->set_date_paid(time());
						$O->save();
					}

					return true;
				}

				// Not captured, or not known: the order is held for a check
				if (in_array($O->get_status(), [ 'processing', 'completed', 'paid' ], true))
					$O->update_status('on-hold', $Pr && !$Pr->is_processing() && 'capture' == $Pr->transaction_type
						? __('The capture was not made, check the payment.', 'payneteasy-payment-gateway')
						: __('The result of the capture is not known, check the payment.', 'payneteasy-payment-gateway'));

				return false;
			}
		}

		private function order($order_id=null): object {
			if (empty($order_id))
				throw new \Exception('Order ID is empty.');

			if (!ctype_digit($order_id = (string)$order_id))
				throw new \Exception('Invalid order ID.');

			if ($O = wc_get_order($order_id))
				return $O;
			else
				throw new \Exception('Order not found.');
		}

		// Per-order lock for the customer return and the webhook, held until the end of the request.
		private function lock_order($order_id): void {
			global $wpdb;

			if (!ctype_digit($order_id = (string)$order_id))
				return; # order() reports the invalid id

			$name = 'payneteasy_'.md5(DB_NAME.$wpdb->prefix.(int)$order_id); # lock names are server-wide

			// A connection-scoped mutex cannot use the object cache. Acquire and release on this connection.
			if ('1' !== (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT)))
				throw new Payneteasy_LockException('Order is busy.');

			// Register before clearing caches so failures and early exits also release the mutex.
			register_shutdown_function(fn() => $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)));
			self::forget_order((int)$order_id);
		}

		private static function forget_order(int $order_id): void {
			try {
				clean_post_cache($order_id);
				wp_cache_delete($order_id, 'post_meta');
				wp_cache_delete('order-items-'.$order_id, 'orders');

				if (class_exists('WC_Cache_Helper'))
					wp_cache_delete(\WC_Cache_Helper::get_cache_prefix('orders').'refunds'.$order_id, 'orders');

				// The order cache of the custom order tables, when the shop has turned it on
				if (function_exists('wc_get_container') && class_exists('\Automattic\WooCommerce\Caches\OrderCache'))
					wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order_id);
			}
			catch (\Throwable $ignored) {}
		}

		private function init_config(): PneConfig {
			foreach (explode(' ', 'notify_url title description enabled') as $k)
				$this->$k = $this->get_option($k);

			return PneConfig::fetchkey_only(fn($k) => (strpos($k, 'IS_') === 0) ? 'yes' == $this->get_option($k) : ($this->get_option($k) ?? ''));
		}

		private function return_url(object $O): string
			{ return home_url("?wc-api={$this->id}_return&orderId={$O->get_id()}&key=".$O->get_order_key()); }

		/**
		 * A card sale of the order without an answer, sent at $since: the gateway is asked for the
		 * sale by the order number. A sale of this order that the order does not know yet, of the
		 * order total and currency, an operation of the configured kind (sale or preauth) created
		 * around $since, becomes the attempt of
		 * the order (TRUE). Any other answer changes nothing (FALSE).
		 */
		private function lookup_lost_sale(object $O, int $since): bool {
			$order_id = (string)$O->get_id();
			if ($since <= 0)
				return false;

			try {
				$r = $this->Api->status_by_order([ 'client_orderid' => $order_id ]);
			}
			catch (\Throwable $e) {
				PneApi::log_error("lookup_lost_sale $order_id: the sale was not looked up by the order number (".get_class($e).')');
				return false;
			}

			$f = fn(string $k): string => is_scalar($r[$k] ?? null) ? trim((string)$r[$k]) : '';
			$paynet_id = $f('paynet-order-id');
			if ($f('merchant-order-id') !== $order_id || !preg_match('/^[1-9][0-9]{0,18}$/', $paynet_id)) {
				if ($f('merchant-order-id') === $order_id && !($f('status') === 'error' && $f('error-message') === 'ORDER_NOT_FOUND'))
					PneApi::log_error("lookup_lost_sale $order_id: the sale was not found by the order number: "
						.(preg_match('/^[a-z-]{1,20}$/', $f('status')) ? $f('status') : '?').' '
						.(preg_match('/^[A-Z_]{1,64}$/', $f('error-message')) ? $f('error-message') : ''));
				return false;
			}

			// A sale the order already knows is not the lost one
			$known = array_merge([ (string)$O->get_meta('_payneteasy_attempt'), $this->paynet_id($O),
				(string)(((array)($O->get_meta('_payneteasy_form') ?: []))['id'] ?? '') ],
				array_map('strval', (array)($O->get_meta('_payneteasy_extra_payments') ?: [])));
			if (in_array($paynet_id, $known, true))
				return false;

			// The same order number may belong to another shop on the endpoint or to an old database:
			// only the sale of the order total and currency, created around the time of the attempt,
			// is taken (the gateway gives the time with its zone)
			$created = strtotime($f('transaction-date'));
			if (strtolower($f('transaction-type')) !== ($this->Api->is_preauth() ? 'preauth' : 'sale') || !is_numeric($f('amount'))
					|| (int)round((float)$f('amount') * 100) !== (int)round((float)$O->get_total() * 100)
					|| strtoupper($f('currency')) !== strtoupper($O->get_currency())
					|| !$created || $created < $since - 600 || $created > $since + 3600) {
				PneApi::log_error("lookup_lost_sale $order_id: the payment $paynet_id found by the order number is not the sale of this order (operation, amount, currency or time), not attached");
				if (!in_array($paynet_id, $noted = array_map('strval', (array)($O->get_meta('_payneteasy_lookup_noted') ?: [])), true)) {
					/* translators: %s: payment ID. */
					$O->add_order_note(sprintf(__('The gateway has a payment %s with the number of this order, but it is not the card payment of this order without an answer (operation, amount, currency or time differ). It is not attached: check it in the PaynetEasy account.', 'payneteasy-payment-gateway'), $paynet_id));
					$O->update_meta_data('_payneteasy_lookup_noted', array_merge($noted, [ $paynet_id ]));
					$O->save();
				}
				return false;
			}

			$O->set_transaction_id($paynet_id);
			$O->update_meta_data('_payneteasy_attempt', $paynet_id);
			$O->delete_meta_data('_payneteasy_unknown_until');
			/* translators: %s: payment ID. */
			$O->add_order_note(sprintf(__('The card payment %s, whose request got no answer, was found in the PaynetEasy gateway and attached to the order.', 'payneteasy-payment-gateway'), $paynet_id));
			$O->save();

			return true;
		}

		private function make_sale(object $O): array {
			[ $order_id, $email, $total, $return_url ] = [ $O->get_id(), $O->get_billing_email(), $O->get_total(), $this->return_url($O) ];

			$this->sale_answered = false;
			$response = $this->Api->sale(Checkout::fields($this->Cfg, $this->get_post_data()) + [
				'client_orderid' => $order_id,
				'order_desc' => self::order_description($O),
				'amount' => $total,
				'currency' => $O->get_currency(),
				'address1' => $O->get_billing_address_1(),
				'city' => $O->get_billing_city(),
				'zip_code' => $O->get_billing_postcode(),
				'country' => $O->get_billing_country(),
				'state' => $O->get_billing_state(),
				'phone' => $O->get_billing_phone(),
				'email' => $email,
				'ipaddress' => Checkout::ip(),
				'first_name' => $O->get_shipping_first_name() ?: $O->get_billing_first_name(),
				'last_name'  => $O->get_shipping_last_name() ?: $O->get_billing_last_name(),
				'redirect_url' => $return_url,
				'server_callback_url' => home_url('?wc-api=wc_payneteasy_webhook') ] +
				($this->Cfg->IS_SSN_REQUIRED && $this->notify_url !== '' ? ['notify_url' => $this->notify_url] : []));

			// The gateway answered the sale: a failure from here on may follow a charge
			$this->sale_answered = true;

			// A card sale answer without a gateway id: the sale may have been made, its result is not known
			if (!preg_match('/^[1-9][0-9]{0,18}$/D', trim((string)($response['paynet-order-id'] ?? ''))))
				throw new Payneteasy_UnknownResult('The answer to the card sale has no gateway id');

			$this->sale_id = trim((string)$response['paynet-order-id']);
			$O->set_transaction_id($response['paynet-order-id']);
			// The attempt of this module: the transaction id of the order may come from another method
			$O->update_meta_data('_payneteasy_attempt', (string)$response['paynet-order-id']);
			// The form of the attempt, with the amount it was created for
			$has_url = !empty($response['redirect-url']) && Redirect::valid($response['redirect-url']);
			$O->update_meta_data('_payneteasy_form', $has_url ? [ 'id' => $this->sale_id,
				'url' => $response['redirect-url'], 'amount' => (string)$total, 'currency' => $O->get_currency() ] : []);
			$O->save();
			$this->sale_saved = true;
			if (!$has_url)
				unset($response['redirect-url']);

			return $response;
		}

		private function check_PaymentStatus(object $O, $paynet_id = null): Payneteasy_PaymentStatus {
			$paynet_id = (string)($paynet_id ?: $this->paynet_id($O));
			$response = $this->Api->status([ 'client_orderid' => $O->get_id(), 'orderid' => $paynet_id ]);

			// The gateway answers for any transaction id: only an answer that names this
			// order and this payment is used, otherwise the order is not changed
			if (trim((string)($response['merchant-order-id'] ?? '')) !== (string)$O->get_id()
					|| trim((string)($response['paynet-order-id'] ?? '')) !== $paynet_id)
				throw new Payneteasy_StatusMismatch('Gateway status does not match the order.');

			// A partial status response must not be interpreted as a declined payment.
			$refused = in_array($response['status'] ?? '', ['error', 'declined', 'filtered'], true);
			if (empty($response['status']) || (!$refused && empty($response['transaction-type'])))
				throw new PneTransportException('Incomplete payment status.');

			return new Payneteasy_PaymentStatus($response);
		}

		private function paynet_id(object $O): string
			{ return (string)$O->get_transaction_id(); }

		// What went wrong, for an order note: plain words, the class name goes to the log only
		private static function error_text(\Throwable $e): string {
			if ($e instanceof PneTransportException)
				return __('no usable answer from the gateway', 'payneteasy-payment-gateway');
			if ($e instanceof PneException)
				return $e->getCode() > 0
					/* translators: %d: gateway error code. */
					? sprintf(__('refused by the gateway, code %d', 'payneteasy-payment-gateway'), $e->getCode())
					: __('the request was not completed, see the PaynetEasy log', 'payneteasy-payment-gateway');
			if ($e instanceof Payneteasy_StatusMismatch)
				return __('the gateway answer does not match this order', 'payneteasy-payment-gateway');
			if ($e instanceof Payneteasy_LockException)
				return __('another operation on this order is in progress', 'payneteasy-payment-gateway');

			return __('internal error, see the PaynetEasy log', 'payneteasy-payment-gateway');
		}

		// An amount with two decimals and the currency, as the gateway uses it
		private static function amount_text($amount, string $currency): string
			{ return number_format((float)$amount, 2, '.', '').' '.$currency; }

		private function order_exception_note(object $O, PneException $e, string $extra_action=''): string {
			/* translators: %s: what went wrong. */
			$O->add_order_note(sprintf(__('PaynetEasy gateway error: %s.', 'payneteasy-payment-gateway'), self::error_text($e)));

			if (self::DO_RECHECK_STATUS == $extra_action) {
				try {
					if ($O->get_status() != ($after = $this->OrderStatus->set($O, $this->check_PaymentStatus($O))))
						return $after;
				}
				catch (\Throwable $e) {}
			}

			return '';
		}

		private static function order_description(object $O): string {
			$currency = $O->get_currency();

			return implode(";\n", array_map(fn($item) =>
				$item instanceof \WC_Order_Item_Product
					? 'item #'.($item->get_variation_id() ?: $item->get_product_id())." \"{$item->get_name()}\" x {$item->get_quantity()}: {$item->get_total()} $currency"
					: ($item instanceof \WC_Order_Item_Coupon
						? "\"{$item->get_code()}\" {$item->get_type()}, discount: {$item->get_discount()} $currency"
						: "\"{$item->get_name()}\" {$item->get_type()}: {$item->get_total()} $currency"),
				$O->get_items(['line_item', 'fee', 'shipping', 'coupon'])));
		}

		private static function admin_notice(string $message): void
			{ set_transient('payneteasy_notice_'.get_current_user_id(), $message, MINUTE_IN_SECONDS); }
	}

	class Payneteasy_SettingsForm {
		public static function init(PneConfig $Cfg): array {
			$endpointid_label = $Cfg->IS_MULTICURR ? __('Endpoint Group ID', 'payneteasy-payment-gateway') : __('Endpoint ID', 'payneteasy-payment-gateway');

			$form_fields = [
				[ 'enabled?', __('Enable/Disable', 'payneteasy-payment-gateway'), null, __('Enable the PaynetEasy payment system', 'payneteasy-payment-gateway') ],
				[ 'title', __('Title', 'payneteasy-payment-gateway'), __('This controls the title which the user sees during checkout', 'payneteasy-payment-gateway') ],
				[ 'description', __('Customer Message', 'payneteasy-payment-gateway'), __('The message which you want it to appear to the customer in the checkout page', 'payneteasy-payment-gateway') ],
				[ 'IS_LIVE?', __('Live mode', 'payneteasy-payment-gateway'), [ __('Sandbox mode is on', 'payneteasy-payment-gateway'), __('Live mode is on', 'payneteasy-payment-gateway') ], __('Enable live mode', 'payneteasy-payment-gateway') ],
				[ 'IS_MULTICURR?', __('Multiple currencies', 'payneteasy-payment-gateway'), [ __('Single currency mode', 'payneteasy-payment-gateway'), __('Multicurrency mode', 'payneteasy-payment-gateway') ], __('Support multiple currencies', 'payneteasy-payment-gateway') ],
				[ 'SANDBOX_URL*', __('Gateway url (SANDBOX)', 'payneteasy-payment-gateway'), __('Sandbox\'s API URL, e.g. https://sandbox.payneteasy.com/paynet', 'payneteasy-payment-gateway'), null, __('Enter sandbox url', 'payneteasy-payment-gateway') ],
				[ 'SANDBOX_END_POINT*',
					[ '<span class="payneteasy-is-multi payneteasy-endpointid-label">%s</span>', $endpointid_label ],
					/* translators: %s: endpoint label. */
					[ '<span class="payneteasy-endpointid-label">%s</span>', sprintf(__("Sandbox's %s is required to call the API", 'payneteasy-payment-gateway'), $endpointid_label) ], null, __('Enter sandbox Endpoint ID or Endpoint Group ID', 'payneteasy-payment-gateway') ],
				[ 'SANDBOX_LOGIN*', __('Login', 'payneteasy-payment-gateway'), __('Sandbox\'s Login is required to call the API', 'payneteasy-payment-gateway'), null, __('Enter sandbox Login', 'payneteasy-payment-gateway') ],
				[ 'SANDBOX_CONTROL_KEY*', __('Control key', 'payneteasy-payment-gateway'), __('Sandbox\'s Control key is required to call the API', 'payneteasy-payment-gateway'), null, __('Enter sandbox Control key', 'payneteasy-payment-gateway') ],
				[ 'LIVE_URL*', __('Gateway url (LIVE)', 'payneteasy-payment-gateway'), __('Merchant\'s API URL, e.g. https://gate.payneteasy.com/paynet', 'payneteasy-payment-gateway'), null, __('Enter live url', 'payneteasy-payment-gateway') ],
				[ 'LIVE_END_POINT*',
					[ '<span class="payneteasy-is-multi payneteasy-endpointid-label">%s</span>', $endpointid_label ],
					/* translators: %s: endpoint label. */
					[ '<span class="payneteasy-endpointid-label">%s</span>', sprintf(__("Merchant's %s is required to call the API", 'payneteasy-payment-gateway'), $endpointid_label) ], null, __('Enter live Endpoint ID or Endpoint Group ID', 'payneteasy-payment-gateway') ],
				[ 'LIVE_LOGIN*', __('Login', 'payneteasy-payment-gateway'), __('Merchant\'s Login is required to call the API', 'payneteasy-payment-gateway'), null, __('Enter live Login', 'payneteasy-payment-gateway') ],
				[ 'LIVE_CONTROL_KEY*', __('Control key', 'payneteasy-payment-gateway'), __('Merchant\'s Control key is required to call the API', 'payneteasy-payment-gateway'), null, __('Enter live Control key', 'payneteasy-payment-gateway') ],
				[ 'IS_FORM?', __('Integration method', 'payneteasy-payment-gateway'), [ __('Direct mode', 'payneteasy-payment-gateway'), __('Form mode', 'payneteasy-payment-gateway') ], __('Enable form mode', 'payneteasy-payment-gateway') ],
				[ 'IS_PREAUTH?', __('Authorize only', 'payneteasy-payment-gateway'), [ __('Sale mode', 'payneteasy-payment-gateway'), __('Preauth + capture mode', 'payneteasy-payment-gateway') ], __('Enable two-stage payments (preauth + capture)', 'payneteasy-payment-gateway'), null, 'IS_CAPTURE_MANUAL' ],
				[ 'IS_CAPTURE_MANUAL?', __('Manual capture', 'payneteasy-payment-gateway'), [ __('Automatic capture', 'payneteasy-payment-gateway'), __('Manual capture', 'payneteasy-payment-gateway') ], __('Enable manual capture', 'payneteasy-payment-gateway') ],
				[ 'IS_SSN_REQUIRED?', __('Require CPF', 'payneteasy-payment-gateway'), [ __('CPF is not required', 'payneteasy-payment-gateway'), __('Show CPF input field at checkout page', 'payneteasy-payment-gateway') ], __('Require Document Number (CPF)', 'payneteasy-payment-gateway'), null, 'notify_url' ],
				[ 'notify_url', __('Notify url', 'payneteasy-payment-gateway'), __('Notify gate url', 'payneteasy-payment-gateway'), null, __('Enter notify gate url', 'payneteasy-payment-gateway') ],
				[ 'maintenance' ],
				[ 'delete_data_on_uninstall?', __('Remove data on uninstall', 'payneteasy-payment-gateway'), __('Requires define(\'PAYNETEASY_UNINSTALL_DATA\', true) in wp-config.php', 'payneteasy-payment-gateway'), __('Delete plugin settings and logs', 'payneteasy-payment-gateway') ] ];

			return array_reduce(array_map(fn(array $def) => self::form_field($Cfg, $def), $form_fields), 'array_merge', []);
		}

		private static function form_field(PneConfig $Cfg, array $def): array {
			[ $key, $title, $descr, $label, $placeholder, $dependant ] = array_pad($def, 6, null);

			$field = [];

			if ('*' == substr($key, -1)) {
				$key = chop($key, '*');
				// A stored control key is not shown: its empty field keeps it, so it is not required then
				if (!('_CONTROL_KEY' === substr($key, -12) && '' !== trim((string)$Cfg->$key)))
					$field['custom_attributes'] = [ 'required' => 'required' ];
				else
					$field['custom_attributes'] = [ 'data-payneteasy-stored' => '1' ];
			}
			elseif (isset($dependant))
				$field['custom_attributes'] = [ 'data-toggle-dependant' => $dependant ];

			if (count($def) == 1)
				[ $type, $title, $field['class'] ] = [ 'title', __('Maintenance', 'payneteasy-payment-gateway'), 'payneteasy-section-title' ];
			elseif ('?' == substr($key, -1)) {
				[ $type, $key, $field['default'] ] = [ 'checkbox', chop($key, '?'), 'no' ];
				if (is_array($descr)) {
					[ $off, $on ] = $Cfg->$key ? [ ' hidden', '' ] : [ '', ' hidden' ];
					$descr = [ "<span{$off} id=\"payneteasy-{$key}-desc-off\">%s</span><span{$on} id=\"payneteasy-{$key}-desc-on\">%s</span>", ...$descr ];
				}
				elseif (!isset($label))
					[ $label, $descr ] = [ $descr, null ];
			}
			elseif ('description' == $key)
				[ $type, $field['default'] ] = [ 'textarea', __('Pay with PaynetEasy', 'payneteasy-payment-gateway') ];
			elseif ('_CONTROL_KEY' === substr($key, -12))
				[ $type, $placeholder ] = [ 'password', '' !== trim((string)$Cfg->$key) ? __('Saved; enter a new key to change it', 'payneteasy-payment-gateway') : $placeholder ];
			else
				$type = 'text';

			return [ $key => array_filter(array_merge($field,
				[ 'type' => $type, 'title' => self::_U($title), 'label' => self::_U($label), 'description' => self::_U($descr), 'placeholder' => self::_U($placeholder) ])) ];
		}

		private static function _U($arg): ?string {
			if (is_array($arg)) {
				$mask = array_shift($arg);
				return sprintf($mask, ...$arg);
			}

			return $arg;
		}
	}

	class Payneteasy_CheckoutForm {
		private static function labels(): array {
			return [
				'credit_card_number' => __('Card Number', 'payneteasy-payment-gateway'),
				'cvv2'               => __('CVC', 'payneteasy-payment-gateway'),
				'expire_month'       => __('Expiry month', 'payneteasy-payment-gateway'),
				'expire_year'        => __('Expiry year', 'payneteasy-payment-gateway'),
				'card_printed_name'  => __('Printed name', 'payneteasy-payment-gateway'),
				'ssn'                => __('Document Number (CPF)', 'payneteasy-payment-gateway') ];
		}

		public static function show(string $id, string $description, PneConfig $Cfg): void {
			if (!empty($description))
				echo wp_kses_post(wpautop(wptexturize($description)));

			echo '<fieldset id="wc-'.esc_attr($id).'-cc-form" class="wc-credit-card-form wc-payment-form" style="background:transparent">';
			do_action('woocommerce_credit_card_form_start', $id);

			[ $cc, $year, $mon, $name ] = $Cfg->IS_LIVE
				? [ '', '', '', '' ]
				: Payneteasy_Gateway::test_card();

			if ($Cfg->IS_FORM) {
				if ($Cfg->IS_SSN_REQUIRED)
					echo wp_kses(self::payment_form_field('ssn', [ 'autocomplete' => 'off' ]), self::allowed_fields());
			}
			else {
				$months = array_combine($mm = array_map(fn($n) => sprintf('%02d', $n), range(1, 12)), $mm);
				$year_now = (int)wp_date('Y');
				$years = array_combine($yy = array_map('strval', range($year_now, $year_now+15)), $yy);

				echo wp_kses(self::payment_form_row(
						self::payment_form_field('credit_card_number', [ 'autocomplete' => 'cc-number', 'custom_attributes' => [ 'inputmode' => 'numeric' ] ], $cc),
						self::payment_form_field('cvv2', [ 'autocomplete' => 'off', 'minlength' => 3, 'maxlength' => 4 ], '', 'password'))
					.self::payment_form_row(
						self::payment_form_field('expire_month', [ 'options' => ['' => 'MM'] + $months, 'input_class' => ['input-text'] ], "$mon"),
						self::payment_form_field('expire_year', [ 'options' => ['' => 'YYYY'] + $years, 'input_class' => ['input-text'] ], "$year"))
					.self::payment_form_field('card_printed_name', [ 'autocomplete' => 'cc-name', 'placeholder' => __('Printed name', 'payneteasy-payment-gateway') ], $name), self::allowed_fields());

				if ($Cfg->IS_SSN_REQUIRED)
					echo wp_kses(self::payment_form_field('ssn', [ 'autocomplete' => 'off' ]), self::allowed_fields());
			}

			do_action('woocommerce_credit_card_form_end', $id);
			echo '<div class="clear"></div></fieldset>';
		}

		private static function allowed_fields(): array {
			$attributes = array_fill_keys(['class', 'type', 'id', 'name', 'value', 'placeholder', 'autocomplete',
				'inputmode', 'required', 'maxlength', 'minlength', 'aria-required', 'aria-invalid', 'aria-describedby'], true);
			return [
				'div' => ['class' => true], 'p' => ['class' => true, 'id' => true, 'data-priority' => true],
				'span' => ['class' => true, 'aria-hidden' => true], 'abbr' => ['class' => true, 'title' => true],
				'label' => ['for' => true, 'class' => true], 'input' => $attributes, 'select' => $attributes,
				'option' => ['value' => true, 'selected' => true],
			];
		}

		private static function payment_form_row(string ...$fields): string
			{ return '<div>'.implode('', $fields).'</div>'; }

		private static function payment_form_field(string $key, array $extra, string $value='', string $type='text'): string {
			return woocommerce_form_field($key, array_merge([
				'type' => isset($extra['options']) ? 'select' : $type,
				'label' => self::labels()[$key],
				'class' => ['form-row-wide'],
				'return' => true,
				'required' => true ], $extra), $value);
		}
	}

	class Payneteasy_OrderStatusExpander {
		private static function statuses(): array {
			return [
				'wc-chargeback' => [
					'label' => _x('Chargeback', 'Order status', 'payneteasy-payment-gateway'),
					/* translators: %s: order count. */
					'label_count' => _n_noop('Chargeback <span class="count">(%s)</span>', 'Chargeback <span class="count">(%s)</span>', 'payneteasy-payment-gateway'),
				],
				'wc-authorized' => [
					'label' => _x('Authorized', 'Order status', 'payneteasy-payment-gateway'),
					/* translators: %s: order count. */
					'label_count' => _n_noop('Authorized <span class="count">(%s)</span>', 'Authorized <span class="count">(%s)</span>', 'payneteasy-payment-gateway'),
				],
				'wc-void' => [
					'label' => _x('Voided', 'Order status', 'payneteasy-payment-gateway'),
					/* translators: %s: order count. */
					'label_count' => _n_noop('Voided <span class="count">(%s)</span>', 'Voided <span class="count">(%s)</span>', 'payneteasy-payment-gateway'),
				],
				'wc-paid' => [
					'label' => _x('Paid', 'Order status', 'payneteasy-payment-gateway'),
					/* translators: %s: order count. */
					'label_count' => _n_noop('Paid <span class="count">(%s)</span>', 'Paid <span class="count">(%s)</span>', 'payneteasy-payment-gateway'),
				],
			];
		}

		public static function hook_order_statuses(array $statuses): array {
			return array_merge($statuses, array_map(fn($definition) => $definition['label'], self::statuses()));
		}

		public static function hook_register_custom_statuses(array $statuses): array {
			$flags = [
				'public' => false,
				'exclude_from_search' => false,
				'show_in_admin_all_list' => true,
				'show_in_admin_status_list' => true,
			];
			return array_merge($statuses, array_map(fn($definition) => $flags + $definition, self::statuses()));
		}

		public static function hook_paid_statuses(array $statuses): array
			{ return array_merge($statuses, ['paid']); }

		public static function hook_payment_complete_from(array $statuses, $order = null): array
			{ return $order && PAYNETEASY_PLUGIN_ID == $order->get_payment_method() ? array_merge($statuses, ['paid']) : $statuses; }

		public static function hook_payment_complete_to(string $status, $order_id = null, $order = null): string
			{ return $order && PAYNETEASY_PLUGIN_ID == $order->get_payment_method() ? 'paid' : $status; }

		public static function hook_email_paid($order_id, $order): void {
			// The email class may be removed by a filter or another plugin
			if ($Email = WC()->mailer()->get_emails()['WC_Email_Customer_Processing_Order'] ?? null)
				$Email->trigger($order_id, $order);
		}
	}

	class Payneteasy_OrderStatusHandler {
		private array $_status_map;

		function __construct() {
			$this->_status_map = [
				'sale/approved' => 'paid',
				'sale/processing' => 'on-hold',
				'sale/unknown,chain_declined' => '!on-hold',

				'preauth/approved' => 'authorized',
				'preauth/processing' => 'on-hold',
				'preauth/unknown,chain_declined' => '!on-hold',

				'cancel/approved' => 'cancelled',
				'void/approved'   => 'void',

				'chargeback/approved' => 'chargeback',
				'chargeback/*'        => '!chargeback_rejected',

				'reversal/approved'   => 'refunded',
				'reversal/processing' => '!refund_pending',
				'reversal/*'          => '!refund_rejected',

				'cancel/*'            => '!cancel_rejected',
				'void/*'              => '!void_rejected',

				'capture/approved'    => 'paid',
				'capture/*'           => '!capture_rejected' ];
		}

		// Order statuses in which the order still waits for the result of a sale or preauth.
		private const AWAITING = [ 'pending', 'on-hold', 'failed' ];

		// Transactions on an existing payment; any other type is the payment itself (sale, preauth).
		private const AFTER_PAYMENT = [ 'capture', 'cancel', 'void', 'reversal', 'chargeback' ];

		public function is_awaiting(object $O): bool
			{ return in_array($O->get_status(), self::AWAITING, true); }

		public function action(Payneteasy_PaymentStatus $Pr): string
			{ return $this->status_map("$Pr") ?: 'unpaid'; }

		// The gateway answer of a capture covers the whole order total
		public function is_captured_in_full(object $O, Payneteasy_PaymentStatus $Pr): bool
			{ return $this->is_paid_in_full($O, $Pr); }

		private function is_paid_in_full(object $O, Payneteasy_PaymentStatus $Pr): bool {
			return is_numeric($amount = trim((string)$Pr->amount))
				&& strtoupper(trim((string)$Pr->currency)) === strtoupper($O->get_currency())
				&& (int)round((float)$amount * 100) === (int)round((float)$O->get_total() * 100);
		}

		private function status_map(string $payment_status): string {
			if (is_null($entry = ($map = $this->_status_map)[$lookup = $payment_status] ?? $map[($t = strstr($lookup, '/', true)).'/*'] ?? null)
					&& ($pick = array_key_first(array_filter($map,
						fn($k) => "$t/" == substr($k, 0, 1+strlen($t)) && in_array(substr($lookup, 1+strlen($t)), explode(',', substr($k, 1+strlen($t)))), ARRAY_FILTER_USE_KEY))))
				$entry = $map[$pick];

			return $entry ?? '';
		}

		public function is(object $O, string $payment_status): bool {
			return ($entry = $this->status_map($payment_status))
				? $O->get_status() == $entry
				: $O->get_status() == 'failed';
		}

		public function set(object $O, Payneteasy_PaymentStatus $Pr, bool $make_notes=true, bool $force=false): string {
			$action = $this->action($Pr);
			$is_payment = !in_array((string)$Pr->transaction_type, self::AFTER_PAYMENT, true);

			// The result of the payment itself changes only an order that waits for it
			// (the merchant may have cancelled, refunded or completed the order since).
			if ($is_payment && !$force && !$this->is_awaiting($O)) {
				// E.g. WooCommerce cancelled the unpaid order on timeout, then the customer paid:
				// tell the merchant once, do not reopen the order.
				if ('cancelled' == $O->get_status() && in_array($action, [ 'paid', 'authorized' ], true)
						&& $O->get_meta('_payneteasy_late_payment') !== ($paynet_id = (string)$Pr->paynet_order_id)) {
					/* translators: %s: payment ID. */
					$O->add_order_note(sprintf(__('Gateway approved payment %s for the cancelled order. Check the order and refund the payment if needed.', 'payneteasy-payment-gateway'), $paynet_id));
					$O->update_meta_data('_payneteasy_late_payment', $paynet_id);
					$O->save();
				}

				return $O->get_status();
			}

			// A capture reported for an order the merchant has refunded, cancelled or failed
			// does not reopen it: the merchant gets a note, once per payment
			if (!$force && 'capture' === (string)$Pr->transaction_type && 'paid' == $action && in_array($O->get_status(), [ 'refunded', 'cancelled', 'failed' ], true)) {
				if ($O->get_meta('_payneteasy_late_capture') !== ($paynet_id = (string)$Pr->paynet_order_id)) {
					/* translators: 1: payment ID, 2: order status. */
					$O->add_order_note(sprintf(__('Gateway reports a captured payment %1$s for the order in status "%2$s". The order is not changed: check the payment.', 'payneteasy-payment-gateway'), $paynet_id, $O->get_status()));
					$O->update_meta_data('_payneteasy_late_capture', $paynet_id);
					$O->save();
				}

				return $O->get_status();
			}

			// Never move an order back from processing/completed to paid.
			if ('paid' == $action && $O->is_paid())
				return $O->get_status();

			// A capture pays the order only for the whole order total
			// The note is added once, when the order is put on hold: repeated callbacks add nothing
			if ('capture' === (string)$Pr->transaction_type && 'paid' == $action && !$this->is_paid_in_full($O, $Pr)) {
				if ($O->get_status() != 'on-hold') {
					/* translators: 1: captured amount, 2: order total. */
					$O->add_order_note(sprintf(__('Captured amount %1$s does not match the order total %2$s.', 'payneteasy-payment-gateway'), trim($Pr->amount.' '.$Pr->currency), $O->get_total().' '.$O->get_currency()));
					$O->update_status('on-hold');
				}

				return 'on-hold';
			}

			if ($is_payment && in_array($action, [ 'paid', 'authorized' ], true) && !$this->is_paid_in_full($O, $Pr)) {
				if ($O->get_status() != 'on-hold') {
					/* translators: 1: paid amount, 2: order total. */
					$O->add_order_note(sprintf(__('Paid amount %1$s does not match the order total %2$s.', 'payneteasy-payment-gateway'), trim($Pr->amount.' '.$Pr->currency), $O->get_total().' '.$O->get_currency()));
					$O->update_status('on-hold');
				}

				return 'on-hold';
			}

			switch ($action) {
				case '!refund_rejected':
					// total-reversal-amount is the total the gateway has refunded: the declined
					// refund is the local amount above it. Without the total nothing is removed.
					if (is_numeric($total = trim((string)$Pr->total_reversal_amount))
							&& ($declined = round($this->gateway_refunded($O) - (float)$total, 2)) > 0) {
						foreach ($this->gateway_refunds($O) as $Refund) # newest first
							if (round((float)$Refund->get_amount(), 2) == $declined) {
								/* translators: %s: refund amount. */
								$O->add_order_note(sprintf(__('Gateway declined the reversal, local refund of %s removed.', 'payneteasy-payment-gateway'), $Refund->get_amount()));
								$Refund->delete(true);

								if ($O->get_status() == 'refunded') # full refunds only
									$O->update_status('paid', __('Order status restored, the gateway declined the reversal.', 'payneteasy-payment-gateway'));

								break;
							}
					}
					elseif ($make_notes && !is_numeric($total))
						/* translators: %s: payment status. */
						$O->add_order_note(sprintf(__('Gateway declined a reversal: %s. Check the refunds of the order.', 'payneteasy-payment-gateway'), "$Pr"));

					return $O->get_status();

				case '!capture_rejected':
					// A declined capture of an order the merchant has already moved on: held for a check
					if (in_array($O->get_status(), [ 'processing', 'completed', 'paid' ], true) && !$O->get_date_paid())
						/* translators: %s: payment status. */
						$O->update_status('on-hold', sprintf(__('Gateway declined the capture: %s', 'payneteasy-payment-gateway'), "$Pr"));

					return $O->get_status();

				case '!refund_pending':
				case '!cancel_rejected':
				case '!void_rejected':
				case '!chargeback_rejected':
					return $O->get_status();

				case '!on-hold':
					if ($make_notes)
						/* translators: %s: payment status. */
						$O->add_order_note(sprintf(__('Returned status: %s', 'payneteasy-payment-gateway'), "$Pr"));

					$action = 'on-hold';

					break;

				case 'refunded':
					// total-reversal-amount is the total refunded by the gateway; without it the
					// amount is not known and no local refund is created
					if (!is_numeric($total = trim((string)$Pr->total_reversal_amount))) {
						if ($make_notes)
							$O->add_order_note(__('Gateway reported a reversal without its amount. Check the refunds of the order.', 'payneteasy-payment-gateway'));

						return $O->get_status();
					}

					$delta = min(round((float)$total - $this->gateway_refunded($O), 2), round((float)$O->get_total() - (float)$O->get_total_refunded(), 2));

					if ($delta > 0 && !is_wp_error($Refund = wc_create_refund([ 'order_id' => $O->get_id(), 'amount' => $delta, 'reason' => __('Reversal reported by gateway.', 'payneteasy-payment-gateway') ]))) {
						$Refund->update_meta_data('_payneteasy_gateway', '1');
						$Refund->save();
					}

					if ($O->get_total_refunded() < $O->get_total())
						$action = 'partially_refunded';
			}

			$map = [
				'on-hold'    => __('Payment is being processed.', 'payneteasy-payment-gateway'),
				'cancelled'  => __('Payment cancelled.', 'payneteasy-payment-gateway'),
				'void'       => __('Void of payment.', 'payneteasy-payment-gateway'),
				'refunded'   => __('Refund of payment.', 'payneteasy-payment-gateway'),
				'chargeback' => __('Chargeback of payment.', 'payneteasy-payment-gateway'),
				'unpaid'     => [ __('Payment not paid.', 'payneteasy-payment-gateway'), 'failed' ],
				'authorized' => [ __('Payment authorized, awaiting capture.', 'payneteasy-payment-gateway'), null, true ],
				'paid'       => [ __('Payment completed successfully.', 'payneteasy-payment-gateway'), null, true ],
				// A partial refund never changes the order status (a processing/completed order must not go back to paid): note only
				'partially_refunded' => [ __('Partial refund of payment.', 'payneteasy-payment-gateway'), $O->get_status(), null, true ] ];

			[ $text, $status, $extra_actions, $at_least ] = array_pad(is_array($map[$action]) ? $map[$action] : [$map[$action]], 4, null);

			if ($O->get_status() != ($set = $status ?? $action)) {
				$fn_upd = fn() => $O->update_status($set, $text);

				isset($extra_actions)
					? $this->{'extra_actions_for_'.$action}($O, $fn_upd, [ 'details' => $Pr->payment_details() ])
					: $fn_upd();
			}
			elseif (($at_least ?? false) && (string)$O->get_meta('_payneteasy_refund_noted') !== ($noted = (string)$O->get_total_refunded())) {
				// One note per refunded amount: repeated status checks add nothing
				$O->add_order_note($text);
				$O->update_meta_data('_payneteasy_refund_noted', $noted);
				$O->save();
			}

			return $set;
		}

		// Refunds of the order made through the gateway, newest first. Orders refunded by
		// earlier versions have no marks: all their refunds count.
		private function gateway_refunds(object $O): array {
			$this->mark_earlier_refunds($O);

			return array_values(array_filter($O->get_refunds(), fn($R) => '1' === (string)$R->get_meta('_payneteasy_gateway')));
		}

		// Once per order: the refunds it has now were made by earlier versions, which sent
		// every refund through the gateway. Refunds without the mark made later are manual.
		private function mark_earlier_refunds(object $O): void {
			if ('1' === (string)$O->get_meta('_payneteasy_refund_marks'))
				return;

			foreach ($O->get_refunds() as $Refund)
				if ('1' !== (string)$Refund->get_meta('_payneteasy_gateway')) {
					$Refund->update_meta_data('_payneteasy_gateway', '1');
					$Refund->save();
				}

			$O->update_meta_data('_payneteasy_refund_marks', '1');
			$O->save();
		}

		private function gateway_refunded(object $O): float
			{ return round(array_sum(array_map(fn($R) => (float)$R->get_amount(), $this->gateway_refunds($O))), 2); }

		// The refund being made (the newest one of the order) goes through the gateway
		public function mark_gateway_refund(object $O, $amount = null): bool {
			$this->mark_earlier_refunds($O);

			// The refund being made is the newest one that is not marked yet and has the amount of
			// this request (two refunds may be made at the same time: each marks its own)
			$open = array_filter($O->get_refunds(), fn($R) => '1' !== (string)$R->get_meta('_payneteasy_gateway'));
			$mine = null !== $amount ? array_filter($open, fn($R) => round((float)$R->get_amount(), 2) == round((float)$amount, 2)) : [];
			$Refund = array_reduce($mine ?: $open, fn($newest, $R) => !$newest || $R->get_id() > $newest->get_id() ? $R : $newest);

			if ($Refund) {
				$Refund->update_meta_data('_payneteasy_gateway', '1');
				$Refund->save();
			}

			return true;
		}

		// The gateway refund total covers the refunds of the order made through the gateway
		public function is_refund_total(object $O, Payneteasy_PaymentStatus $Pr): bool {
			return is_numeric($total = trim((string)$Pr->total_reversal_amount))
				&& (int)round((float)$total * 100) === (int)round($this->gateway_refunded($O) * 100);
		}

		private function extra_actions_for_authorized(object $O, callable $fn_upd, array $extra): void {
			$O->update_meta_data('_payneteasy_payment_details', $extra['details']);
			// A new payment has no refunds yet: later refunds without the mark are manual
			$O->update_meta_data('_payneteasy_refund_marks', '1');
			$fn_upd();
		}

		private function extra_actions_for_paid(object $O, callable $fn_upd, array $extra): void {
			$this->extra_actions_for_authorized($O, $fn_upd, $extra);
			$O->payment_complete();
		}
	}

	class Payneteasy_PaymentStatus {
		private array $response;

		function __construct(array $response)
			{ $this->response = $response; }

		public function __toString(): string
			{ return ($this->response['transaction-type'] ?? '').'/'.$this->response['status']; }

		public function __get(string $key): ?string
			{ return $this->response[str_replace('_', '-', $key)] ?? null; }

		public function is_processing(): bool
			{ return 'processing' == ($this->response['status'] ?? ''); }

		public function payment_details(): array {
			return array_filter([
				'rrn' => $this->response['processor-rrn'] ?? null,
				'card_type' => $this->response['card-type'] ?? null,
				'card_last4' => $this->response['last-four-digits'] ?? null,
				'approval_code' => $this->response['approval-code'] ?? null ]);
		}
	}
}

function payneteasy_uninstall_gateway(): void {
	// The 1.x installation shares these options, including while deactivated for migration.
	if (!defined('PAYNETEASY_PLUGIN_ID') || is_file(WP_PLUGIN_DIR.'/wc-payneteasy/wc-payneteasy.php'))
		return;
	// Options of the plugin itself (not the settings): removed always, also the names that
	// version 1 and versions up to 2.0.1 used
	delete_option('payneteasy_log_viewer_per_page');
	delete_option('pne_admin_notice_info');
	delete_option('pne_log_viewer_per_page');
	delete_transient('pne_update_info');
	delete_transient('payneteasy/php-plugin-woocommerce'); # the cache of the self updater

	if ('yes' == (get_option('woocommerce_wc_payneteasy_settings')['delete_data_on_uninstall'] ?? '') && ((defined('PAYNETEASY_UNINSTALL_DATA') && true === PAYNETEASY_UNINSTALL_DATA)
			|| (defined('WC_PAYNETEASY_UNINSTALL_DATA') && true === WC_PAYNETEASY_UNINSTALL_DATA))) { # the name of version 1 is still accepted
		// The log files of the plugin: their names start with its id (the suffix depends on the WooCommerce version)
		if (defined('WC_LOG_DIR') && is_dir(WC_LOG_DIR))
			foreach ((scandir(WC_LOG_DIR) ?: []) as $f)
				if (0 === strpos($f, PAYNETEASY_PLUGIN_ID.'-') && '.log' === substr($f, -4))
					wp_delete_file(WC_LOG_DIR.$f);

		delete_option('woocommerce_wc_payneteasy_settings');
	}
}

function payneteasy_register_blocks(): void {
	if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType') || class_exists('Payneteasy_Blocks_Support'))
		return;

	final class Payneteasy_Blocks_Support extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
		protected $name = PAYNETEASY_PLUGIN_ID;

		public function initialize(): void
			{ $this->settings = get_option('woocommerce_wc_payneteasy_settings', []); }

		// As is_available() of the gateway: enabled, and the settings of the current mode are filled in
		public function is_active(): bool {
			$config = PneConfig::fetchkey_only(fn($key) => strpos($key, 'IS_') === 0 ? $this->get_setting($key) === 'yes' : $this->get_setting($key, ''));
			return $this->get_setting('enabled') === 'yes' && Checkout::available($config);
		}

		public function get_payment_method_script_handles(): array {
			wp_register_script('payneteasy-checkout', PAYNETEASY_PLUGIN_URL.'assets/js/checkout.js', ['jquery'], PAYNETEASY_PLUGIN_VERSION, true);
			wp_register_script('payneteasy-blocks', PAYNETEASY_PLUGIN_URL.'assets/js/blocks.js', ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n', 'payneteasy-checkout'], PAYNETEASY_PLUGIN_VERSION, true);
			wp_set_script_translations('payneteasy-blocks', 'payneteasy-payment-gateway');
			return ['payneteasy-blocks'];
		}

		public function get_payment_method_data(): array {
			return [
				'icon' => PAYNETEASY_PLUGIN_URL.'assets/img/payneteasy.png',
				'title' => $this->get_setting('title'),
				'IS_FORM' => $this->get_setting('IS_FORM') == 'yes',
				'supports' => $this->get_supported_features(),
				'description' => $this->get_setting('description'),
				'IS_SSN_REQUIRED' => $this->get_setting('IS_SSN_REQUIRED') == 'yes',
				'currentMonth' => wp_date('Ym'),
				'available' => $this->is_active(),
				'testCard' => $this->get_setting('IS_LIVE') === 'yes' || $this->get_setting('IS_FORM') === 'yes' ? null : Payneteasy_Gateway::test_card('as hash') ];
		}
	}

	add_action('woocommerce_blocks_payment_method_type_registration', fn($registry) => $registry->register(new Payneteasy_Blocks_Support()));
}
