<?php
/**
	* Plugin Name: Payneteasy payment system
	* Plugin URI: https://github.com/payneteasy/php-plugin-woocommerce
	* Description: Allows you to use payment system Payneteasy with the WooCommerce.
	* Version: 1.6.18
	* Author: Payneteasy
	* Author URI: https://payneteasy.com/
	* Text Domain: wc-payneteasy
	* Requires at least: 6.2
	* Requires PHP: 7.4
	* Requires Plugins: woocommerce/woocommerce
	*
	* @package Payneteasy_WooCommerce
	*/

declare(strict_types=1);

if (!defined('ABSPATH')) exit;

define('PNE_PLUGIN_CLASS', 'WC_Payneteasy');
define('PNE_PLUGIN_VERSION', get_file_data(__FILE__, ['version' => 'Version'])['version']);
define('PNE_PLUGIN_URL', plugin_dir_url(__FILE__));
define('PNE_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('PNE_PLUGIN_SLUG', plugin_basename(__DIR__));
define('PNE_PLUGIN_ID', 'wc_payneteasy');

include_once 'Payneteasy.lib.php';
use Payneteasy\PneApi;
use Payneteasy\PneConfig;
use Payneteasy\PneException;
use Payneteasy\PneLogger;
use Payneteasy\PneTransportException;

register_uninstall_hook(__FILE__, 'hook_uninstall_wc_paynet_payment_gateway');

add_action('plugins_loaded', 'hook_init_wc_paynet_payment_gateway');
add_action('woocommerce_blocks_loaded', 'hook_register_wc_payneteasy_blocks_support');
add_filter('woocommerce_payment_gateways', fn(array $methods) => array_merge($methods, [PNE_PLUGIN_CLASS]));
add_action('before_woocommerce_init', function(): void {
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__); });

function hook_init_wc_paynet_payment_gateway(): void {
	if (!class_exists('WC_Payment_Gateway') || class_exists(PNE_PLUGIN_CLASS))
		return;

	add_filter('plugin_action_links_'.PNE_PLUGIN_BASENAME, [PNE_PLUGIN_CLASS, 'hook_plugin_action_links']);
	add_filter('wc_order_statuses', ['WC_Payneteasy_OrderStatusExpander', 'hook_order_statuses']);
	add_filter('woocommerce_register_shop_order_post_statuses', ['WC_Payneteasy_OrderStatusExpander', 'hook_register_custom_statuses']);
	add_filter('woocommerce_order_is_paid_statuses', ['WC_Payneteasy_OrderStatusExpander', 'hook_paid_statuses']);
	add_filter('woocommerce_valid_order_statuses_for_payment_complete', ['WC_Payneteasy_OrderStatusExpander', 'hook_payment_complete_from'], 10, 2);
	add_filter('woocommerce_payment_complete_order_status', ['WC_Payneteasy_OrderStatusExpander', 'hook_payment_complete_to'], 10, 3);
	add_action('woocommerce_order_status_paid', 'wc_downloadable_product_permissions');

	foreach (explode(' ', 'pending on-hold failed authorized') as $from)
		add_action("woocommerce_order_status_{$from}_to_paid", ['WC_Payneteasy_OrderStatusExpander', 'hook_email_paid'], 10, 2);

	trait PneString { private static function _T(string $str, ...$args): string { $t = __($str, PNE_PLUGIN_SLUG); return $args ? sprintf($t, ...$args) : $t; } }

	if (is_admin()) {
		require_once 'WC_Payneteasy/SelfUpdater.php';
		require_once 'WC_Payneteasy/LogViewer.php';
	}

	class WC_Payneteasy_LockException extends \Exception {}
	# The gateway status answer does not name this order and payment
	class WC_Payneteasy_StatusMismatch extends \Exception {}
	# A card sale request that left and got no usable answer
	class WC_Payneteasy_UnknownResult extends \Exception {}

	// An order whose card sale has no known result yet is not cancelled for an unpaid hold of stock
	add_filter('woocommerce_cancel_unpaid_order', [PNE_PLUGIN_CLASS, 'hook_keep_unknown_order'], 10, 2);

	class WC_Payneteasy extends WC_Payment_Gateway { use PneString;
		private $Api, $Cfg, $OrderStatus;
		private bool $sale_answered = false, $sale_saved = false;
		private string $sale_id = '';
		private string $notify_url;

		private const DO_RECHECK_STATUS = 'do_recheck_status';
		private const UNKNOWN_SECONDS = 1800; # how long a card sale without an answer blocks a new sale
		private const TEXT_NOT_STARTED = 'The payment could not be started. Please try again later or choose another payment method.';
		private const TEXT_UNKNOWN = 'The result of the payment is not known yet. Please do not pay again: the store will check the payment and contact you.';
		private const TICKER_LIMIT = 60; # about 4 minutes of automatic status checks on the wait page
		private const TEXT_TRY_LATER = 'The payment status could not be checked now. Please try again in a minute.';
		private const LOCK_TIMEOUT = 40; # seconds, longer than one gateway request
		private const STATUS_WINDOW_MS = 3000; # one wait page status request per order, one run of a signed notification (keep it below the ticker reload, about 3.6 s)
		private const WINDOW_TTL = 30; # seconds a window mark is kept
		private const NOTIFICATION_TYPES = [ 'sale', 'preauth', 'capture', 'return', 'reversal', 'refund', 'cancel', 'void', 'chargeback' ];

		function __construct() {
			$this->id = PNE_PLUGIN_ID;
			$this->icon = apply_filters('woocommerce_payneteasy_icon', PNE_PLUGIN_URL.'assets/img/payneteasy.png');
			$this->method_title = self::_T('Payneteasy online card payment system');
			$this->method_description = self::_T('Allows you to use online card payment system by Payneteasy with the WooCommerce.');
			$this->has_fields = false;
			$this->supports = [
				'products', # avoid potential incompatibility
				'refunds'];

			$this->Api = new PneApi($this->Cfg = $this->init_config(),
				PneLogger::as_plaintext(
					fn($text) => wc_get_logger()->error($text, [ 'source' => PNE_PLUGIN_ID ]),
					fn($text) => wc_get_logger()->info($text, [ 'source' => PNE_PLUGIN_ID ])));

			$this->OrderStatus = new WC_Payneteasy_OrderStatusHandler();
			$this->form_fields = WC_Payneteasy_SettingsForm::init($this->Cfg);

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
			return $cancel && is_object($order) && method_exists($order, 'get_payment_method') && $order->get_payment_method() == PNE_PLUGIN_ID
				&& (int)$order->get_meta('_payneteasy_unknown_until') > time() ? false : $cancel;
		}

		public static function hook_plugin_action_links(array $links): array
			{ return array_merge([ 'settings' => '<a href="'.admin_url('admin.php?page=wc-settings&tab=checkout&section=wc_payneteasy').'">Settings</a>' ], $links); }

		public static function test_card(string $how='as array'): array {
			$values = [ '4444 5555 6666 1111', date('Y')+2, 12, 'Test Name' ];

			return $how == 'as array' ? $values : array_combine(explode(' ', 'ccn year month name'), $values);
		}

		public function hook_enqueue_admin_scripts($hook): void {
			if ('woocommerce_page_wc-settings' == $hook) {
				wp_enqueue_script('payneteasy_admin_settings', PNE_PLUGIN_URL.'assets/js/admin_settings.js', ['jquery'], PNE_PLUGIN_VERSION, true);
				wp_localize_script('payneteasy_admin_settings', 'pneAdminSettings', [ 'field_prefix' => 'woocommerce_wc_payneteasy_' ]);
				wp_enqueue_style('payneteasy_admin_settings', PNE_PLUGIN_URL.'assets/css/admin_settings.css', [], PNE_PLUGIN_VERSION);
			}

			if (($screen = get_current_screen())
					&& $screen->id == \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_screen()
					&& ($O = wc_get_order($_GET['id'] ?? $_GET['post'] ?? ''))) {
				wp_enqueue_script('payneteasy-order-page-script', plugins_url('/assets/js/admin_order.js', __FILE__), ['jquery'], PNE_PLUGIN_VERSION, true);

				$is_order_payneteasy = $O->get_payment_method() == $this->id && !in_array($O->get_status(), ['refunded','chargeback','cancelled']);

				wp_localize_script('payneteasy-order-page-script', 'payneteasy_ajax_var', array_merge([
					'nonce' => wp_create_nonce('payneteasy-ajax-nonce'),
					'api_url' => home_url('/wc-api/wc_payneteasy_ajax'),
					'order_id' => $O->get_id(),
					'is_order_payneteasy' => $is_order_payneteasy ],
					$is_order_payneteasy ? [
						'show_capture' => $O->get_status() == 'authorized' && $this->Cfg->IS_CAPTURE_MANUAL,
						'capture_amount' => $O->get_total(),
						'paynet_order_id' => $this->paynet_id($O) ] : []));
			}

			if ($screen && in_array($screen->id, [\Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_screen(), 'edit-shop_order'], true)) {
				wp_enqueue_style('payneteasy-admin-order', PNE_PLUGIN_URL.'assets/css/admin_order.css', [], PNE_PLUGIN_VERSION);
				wp_add_inline_script('jquery-core', 'jQuery($ => $(".wp-list-table .check-column").addClass("no-link"))');
			}
		}

		public function hook_enqueue_checkout_assets(): void {
			if (is_checkout()) {
				wp_enqueue_style('payneteasy-checkout', PNE_PLUGIN_URL.'assets/css/checkout.css', [], PNE_PLUGIN_VERSION);
				wp_enqueue_script('payneteasy-checkout', PNE_PLUGIN_URL.'assets/js/checkout.js', ['jquery'], PNE_PLUGIN_VERSION, true);
				wp_localize_script('payneteasy-checkout', 'pneCheckoutSettings', [
					'box' => "#wc-{$this->id}-cc-form",
					'row' => '.form-row',
					'invalid' => 'woocommerce-invalid',
					'submit' => [ [ 'form.checkout', "checkout_place_order_{$this->id}" ], [ '#order_review', 'click', '#place_order' ] ] ]);
			}
		}

		public function hook_admin_notice_info(): void {
			if ($notice = get_option('pne_admin_notice_info')) {
				delete_option('pne_admin_notice_info');

				[ $type, $message ] = $notice;
				echo "<div class='notice notice-$type'><p>".esc_html($message).'</p></div>';
			}
		}

		public function hook_ajax_handler(): void {
			try {
				if (empty($action = $_POST['action'])
						|| !wp_verify_nonce($_POST['nonce'] ?? '', 'payneteasy-ajax-nonce')
						|| !current_user_can('manage_woocommerce'))
					throw new \Exception('Invalid call.');

				$O = $this->order($_POST['order_id']);

				// Only orders paid with this payment method
				if ($O->get_payment_method() != $this->id)
					throw new \Exception('Payment method is not "Payneteasy Payment System".');

				// One action on the order at a time (double click, two tabs)
				$this->lock_order($O->get_id());
				$O = $this->order($O->get_id());

				switch ($action) {
					case 'check_status':
						if (($before = $O->get_status()) != ($after = $this->OrderStatus->set($O, $this->check_PaymentStatus($O), true, true))) {
							$O->add_order_note(self::_T('Manual "Check status" changed order status from %s to %s.', $before, $after));
							self::admin_notice('Order status updated.');
						}
						else
							throw new \Exception('Order status not changed.', -1);

						break;

					case 'capture':
						if ($this->process_capture($O, isset($_POST['amount']) ? (float)$_POST['amount'] : null))
							self::admin_notice('paid' == $this->order($O->get_id())->get_status() ? 'Capture completed.' : 'Capture sent, see the order notes for its result.');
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
					PneApi::log_error('ajax: '.get_class($e).': '.$e->getMessage()); # the details are in the log, not in the answer

				wp_send_json([ 'success' => false, $clause => self::_T($e instanceof \Exception ? $e->getMessage() : 'An error occurred, see the log.') ]); # page not reloaded, show text
			}
		}

		public function hook_return_handler(): void {
			try {
				// Non-scalar request values (orderId[]=1) are ignored
				[ $order_id, $key ] = array_map(fn($k) => is_scalar($v = $_GET[$k] ?? '') ? (string)$v : '', [ 'orderId', 'key' ]);

				// The key is checked before the lock: a request with a wrong key does not wait.
				// An unknown order, a refund record and a wrong key get the same answer.
				$Known = ctype_digit($order_id) ? wc_get_order((int)$order_id) : false;
				if (!($Known instanceof \WC_Order) || $key === '' || !hash_equals($Known->get_order_key(), $key))
					throw new \Exception('Bad return request'); # a plain exception: answered 400 with the neutral text

				// Lock, then read the order again: the webhook may be changing it right now
				$this->lock_order($order_id);
				$O = $this->order($order_id);

				// Only orders paid with this payment method
				if ($O->get_payment_method() != $this->id)
					throw new \Exception(self::_T('Payment method is not "Payneteasy Payment System".'));

				// At most one gateway status request per order in STATUS_WINDOW_MS for the wait page. Inside the
				// window the order is answered as it is: a waiting order gets the wait page, any other the order page.
				// The window is claimed under the order lock before the request; a failed request also counts.
				$window = 'pne_o_'.(int)$order_id; # one key for 12 and 012
				$now = (int)round(microtime(true) * 1000);
				$asked = get_transient($window);
				if (is_numeric($asked) && $now - (int)$asked >= 0 && $now - (int)$asked < self::STATUS_WINDOW_MS) {
					if ($this->OrderStatus->is_awaiting($O))
						$this->print_page($this->ticker_html($O, is_scalar($n = $_GET['n'] ?? 0) ? (int)$n : 0));
					else
						wp_redirect($O->get_checkout_order_received_url());
					exit;
				}
				set_transient($window, $now, self::WINDOW_TTL);

				$this->OrderStatus->set($O, $Pr = $this->check_PaymentStatus($O));

				if ($Pr->is_processing() && $Pr->redirect_to && 0 !== stripos((string)$Pr->redirect_to, 'https://'))
					throw new \Exception('The gateway redirect address is not a https address');

				if ($Pr->is_processing() && $Pr->redirect_to)
					wp_redirect($Pr->redirect_to);
				elseif ($Pr->is_processing())
					$this->print_page($Pr->html ?: $this->ticker_html($O, is_scalar($n = $_GET['n'] ?? 0) ? (int)$n : 0));
				else
					wp_redirect($O->get_checkout_order_received_url());

				exit;
			}
			catch (\Throwable $e) {
				if ($e instanceof PneException && isset($O))
					$this->order_exception_note($O, $e);
				elseif (!($e instanceof \Exception))
					PneApi::log_error('return: '.get_class($e).': '.$e->getMessage());

				// A bad request (wrong key, unknown order) is not a server error
				wp_die(esc_html($e instanceof \Exception ? $this->customer_text($e, self::TEXT_TRY_LATER) : self::_T(self::TEXT_TRY_LATER)), '',
					[ 'response' => !($e instanceof \Exception) || $e instanceof PneException || $e instanceof WC_Payneteasy_LockException ? 200 : 400 ]);
			}
		}

		public function hook_webhook_handler(): void {
			// Non-scalar request values (x[]=1) are ignored
			$in = array_map('wp_unslash', array_filter($_GET, 'is_scalar'));
			[ $order_id, $paynet_id, $type, $status ] = [ $in['client_orderid'] ?? '', $in['orderid'] ?? '', $in['type'] ?? '', $in['status'] ?? '' ];
			// Request values go to the log: keep only safe characters
			[ $l_order_id, $l_paynet_id, $l_type, $l_status ] = array_map(fn($v) => substr(preg_replace('/[^\w.-]/', '', (string)$v), 0, 64), [ $order_id, $paynet_id, $type, $status ]);

			try {
				if (!$this->Api->verify_callback_signature($in)) {
					status_header(400); # not sent by the gateway
					throw new \Exception(self::_T('Invalid callback signature.'));
				}

				$verified = true;

				// An order this shop does not have: not a notification for this shop
				if (!ctype_digit((string)$order_id) || !wc_get_order((int)$order_id)) {
					status_header(400);
					throw new \Exception(self::_T('Order #%d not found.', (int)$order_id));
				}

				// Lock first, then read the order: the customer return may be changing it right now
				$this->lock_order($order_id);

				// The same signed notification runs at most once in STATUS_WINDOW_MS: a repeat waits for the lock,
				// then is answered "retry later" without a gateway request. The window is claimed under the order lock,
				// even when this run ends with an error (the gateway repeats a notification later than that).
				// The signature does not cover the type: a known type is part of the key (a capture after a preauth
				// with the same status is another notification), any other type shares one key
				$window = 'pne_n_'.md5((in_array((string)$type, self::NOTIFICATION_TYPES, true) ? (string)$type : '').'|'.(string)$in['control']);
				$now = (int)round(microtime(true) * 1000);
				$seen = get_transient($window);
				if (is_numeric($seen) && $now - (int)$seen >= 0 && $now - (int)$seen < self::STATUS_WINDOW_MS) {
					PneApi::log_info("$l_type/$l_status orderid=$l_paynet_id client_orderid=$l_order_id: the same notification within 3 seconds, repeated");
					status_header(503);
					header('Retry-After: 3');
					die('error');
				}
				set_transient($window, $now, self::WINDOW_TTL);

				if (($O = $this->order($order_id))->get_payment_method() != $this->id) {
					// The customer switched the order to another payment method after a payment attempt of this
					// module: a result of that attempt is told to the merchant, the order itself is not changed
					if ($this->note_switched_order($O, (string)$paynet_id)) {
						PneApi::log_info("$l_type/$l_status orderid=$l_paynet_id client_orderid=$l_order_id: the order has another payment method, merchant note");
						exit('ok');
					}
					status_header(400); # not a payment of this module for the order
					throw new \Exception(self::_T('Payment method is not "Payneteasy Payment System".'));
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
						PneApi::log_info("$l_type/$l_status orderid=$l_paynet_id client_orderid=$l_order_id: the gateway status is not final yet, repeated");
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
								&& !in_array($l_paynet_id, $noted = (array)($O->get_meta('_payneteasy_extra_payments') ?: []), true)) {
							$O->add_order_note(self::_T('Gateway approved one more payment %s of this order (current payment: %s). Check the order and refund the payment if needed.', $l_paynet_id, $current_id));
							$O->update_meta_data('_payneteasy_extra_payments', array_merge($noted, [ $l_paynet_id ]));
							$O->save();
						}

						PneApi::log_info("$l_type/$l_status orderid=$l_paynet_id client_orderid=$l_order_id: not the current payment, order not changed");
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

				PneApi::log_info("$l_type/$l_status orderid=$l_paynet_id client_orderid=$l_order_id");

				exit('ok');
			}
			catch (\Throwable $e) {
				if ($e instanceof PneTransportException || !($e instanceof \Exception))
					status_header(500); # the gateway repeats the notification
				elseif ($e instanceof WC_Payneteasy_LockException || $e instanceof WC_Payneteasy_StatusMismatch)
					status_header(503); # the gateway repeats the notification (the status answer did not name this payment)
				elseif ($e instanceof PneException) {
					// The gateway did not give the status now: the notification is repeated
					status_header(503);

					if (isset($O))
						$this->order_exception_note($O, $e);
				}
				elseif (!empty($verified) && 200 === http_response_code())
					status_header(503); # a signed notification the shop could not process (e.g. the order was not saved): repeated

				PneApi::log_error("$l_type/$l_status orderid=$l_paynet_id client_orderid=$l_order_id -> ".preg_replace('/[\r\n]+/', ' ', $e->getMessage()));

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
				if (!$O->add_order_note(self::_T('Gateway approved the card payment %s of this order after the order was switched to another payment method. This notification did not change the order: check the order and refund the payment (or cancel the authorization) if needed.', $paynet_id))) {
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
				$order->add_order_note(self::_T('The order was moved from "Authorized" without a capture: the payment is not taken. Move the order back to "Authorized" and make the capture on it.'));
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
				self::_T('Card type') => $details['card_type'] ?? null,
				self::_T('Merchant Name') => get_bloginfo('name'),
				self::_T('Merchant Country') => WC()->countries->countries[$country_code] ?? '',
				self::_T('Authorization code') => $details['approval_code'] ?? null,
				self::_T('Customer service contact') => get_option('woocommerce_email_from_address'),
				self::_T('Retrieval Reference Number') => $details['rrn'] ?? null,
				self::_T('Card number, the final 4 digits') => $details['card_last4'] ?? null ]);

			$links = array_filter([
				self::_T('Refund and returns policy') => 'publish' == get_post_status($page_id = wc_get_page_id('refund_returns')) ? get_permalink($page_id) : null,
				self::_T('Merchant online address') => home_url() ]);

			echo '<h3>'.self::_T('Payment details').'</h3><ul>'
				.implode('', array_map(fn($k, $v) => '<li><b>'.esc_html($k).'</b>: '.esc_html($v).'</li>', array_keys($rows), $rows))
				.implode('', array_map(fn($k, $v) => '<li><b>'.esc_html($k).'</b>: <a href="'.esc_url($v).'">'.esc_html($v).'</a></li>', array_keys($links), $links))
				.'</ul>';
		}

		// Card data is entered on the shop page in the direct mode: only over https
		// A method with empty gateway settings cannot take a payment: it is not shown
		public function is_available(): bool {
			$prefix = $this->Cfg->IS_LIVE ? 'LIVE_' : 'SANDBOX_';
			$empty = array_filter([ 'URL', 'END_POINT', 'LOGIN', 'CONTROL_KEY' ], fn($k) => '' === trim((string)$this->Cfg->{$prefix.$k}));

			return parent::is_available() && !$empty && ($this->Cfg->IS_FORM || is_ssl());
		}

		public function payment_fields(): void
			{ WC_Payneteasy_CheckoutForm::show($this->id, $this->description, $this->Cfg); }

		public function validate_fields(): void {
			foreach (WC_Payneteasy_CheckoutForm::LABELS as $f => $label)
				if (empty($_POST[$f]) && ('ssn' == $f ? $this->Cfg->IS_SSN_REQUIRED : !$this->Cfg->IS_FORM))
					wc_add_notice(self::_T('%s is a required field.', '<strong>'.esc_html(self::_T($label)).'</strong>'), 'error');
		}

		// The control key field is shown empty: the stored value is not sent to the browser
		// (decided when the page is shown: a key saved by this request counts as stored)
		public function generate_password_html($key, $data) {
			$attrs = (array)($data['custom_attributes'] ?? []);
			$attrs['autocomplete'] = 'new-password'; # not a sign-in form: the browser must not fill in a saved password
			if ('' !== trim((string)$this->get_option($key))) {
				unset($attrs['required']);
				$attrs['data-pne-stored'] = '1';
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
			$live = isset($_POST[$this->get_field_key('IS_LIVE')]);

			if ($error = $this->Cfg->value_error($k, (string)$v, $live)) {
				WC_Admin_Settings::add_error($error);
				return $this->settings[$k];
			}

			return wc_clean(wp_unslash($v ?? ''));
		}

		public function process_payment($order_id): array {
			// The state of a sale of this call only
			[ $this->sale_answered, $this->sale_saved, $this->sale_id ] = [ false, false, '' ];

			try {
				if (($O = $this->order($order_id))->get_payment_method() != $this->id)
					throw new \Exception(self::_T('Payment method is not "Payneteasy Payment System".'));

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
						return $this->payment_failure(self::TEXT_UNKNOWN);

					$O->delete_meta_data('_payneteasy_unknown_until');
					$O->add_order_note(self::_T('The result of the earlier card payment attempt was not received. Check the PaynetEasy account before this order is paid again.'));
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

						return $this->payment_failure(self::TEXT_TRY_LATER);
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
						if ($legacy && $e instanceof WC_Payneteasy_StatusMismatch) {
							if ($O->get_meta('_payneteasy_legacy_noted') !== $attempt) {
								$O->add_order_note(self::_T('No new payment was started: the transaction id %s of this order is not a PaynetEasy payment of this order. If it belongs to another payment method and the order is not paid, remove the transaction id of the order to allow a PaynetEasy payment.', $attempt));
								$O->update_meta_data('_payneteasy_legacy_noted', $attempt);
								$O->save();
							}
						}
						else
							$O->add_order_note(self::_T('No new payment was started: the status of the earlier payment attempt %s could not be checked (%s). Check the PaynetEasy account before this order is paid again.', $attempt, $e->getMessage()));

						return $this->payment_failure(self::TEXT_UNKNOWN);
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
								&& ($form['currency'] ?? '') === $O->get_currency() && 0 === strpos((string)($form['url'] ?? ''), 'https://'))
							return [ 'result' => 'success', 'redirect' => $form['url'] ];

						// The attempt is still open and its form can not be shown again (the order
						// was changed): no second payable sale while it may still be paid
						return $this->payment_failure(self::TEXT_UNKNOWN);
					}

					// Only a final refusal of the attempt lets a new sale start: any other status
					// (unknown, an approval for another amount) may mean the money was taken
					elseif (!in_array((string)$Pr->status, [ 'declined', 'filtered', 'error' ], true)) {
						$this->OrderStatus->set($O, $Pr);

						return $this->payment_failure(self::TEXT_UNKNOWN);
					}
				}

				$sale = $this->make_sale($O);

				// The customer is sent only to a https address
				if (isset($sale['redirect-url']) && 0 !== stripos((string)$sale['redirect-url'], 'https://'))
					throw new \Exception('The gateway payment link is not a https address');

				if (isset($sale['redirect-url']))
					$O->add_order_note(self::_T('Payment link generated: %s', $sale['redirect-url']));

				return [ 'result' => 'success', 'redirect' => $sale['redirect-url'] ?? $this->return_url($O) ];
			}
			catch (WC_Payneteasy_LockException $e) {
				// Another request works with the order: nothing is changed here
				return $this->payment_failure(self::TEXT_TRY_LATER);
			}
			catch (\Throwable $e) {
				if (!isset($O) || !($O instanceof \WC_Order)) {
					wc_add_notice(esc_html($e instanceof \Exception ? $this->customer_text($e, self::TEXT_NOT_STARTED) : self::_T(self::TEXT_NOT_STARTED)), 'error');
					return [ 'result' => 'failure' ];
				}

				if ($e instanceof PneException)
					$this->order_exception_note($O, $e);
				elseif (!($e instanceof \Exception))
					PneApi::log_error('process_payment: '.get_class($e).': '.$e->getMessage());

				// The card sale was sent and got no answer (or no usable one, or the shop failed after the answer before
				// the attempt was saved): the card may have been charged. A saved attempt is checked as usual by its id.
				if (!$this->Cfg->IS_FORM && (($e instanceof PneTransportException && $e->request_left)
						|| $e instanceof WC_Payneteasy_UnknownResult || ($this->sale_answered && !$this->sale_saved))) {
					// The gateway named the sale but the order was not saved: the attempt is saved again and checked
					// by its id later; only a sale without a known id gets the "unknown" mark
					if ($this->sale_id === '' || (string)$O->get_meta('_payneteasy_attempt') !== $this->sale_id)
						$O->update_meta_data('_payneteasy_unknown_until', time() + self::UNKNOWN_SECONDS);
					$O->add_order_note(self::_T('No answer from the gateway to the card payment request: the payment may have been made. Check it in the PaynetEasy account.'));
					$O->save();

					return $this->payment_failure(self::TEXT_UNKNOWN);
				}

				// The order is read again: only an order that waits for its payment becomes failed
				try {
					$O = $this->order($O->get_id());
					if ($this->OrderStatus->is_awaiting($O))
						$O->update_status('failed', $e->getMessage());
				}
				catch (\Throwable $ignored) {}

				return $this->payment_failure($e instanceof \Exception ? $this->customer_text($e, self::TEXT_NOT_STARTED) : self::_T(self::TEXT_NOT_STARTED));
			}
		}

		private function payment_failure(string $text): array {
			wc_add_notice(esc_html(self::_T($text)), 'error');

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
								PneApi::log_error('refund recheck: '.get_class($e).': '.$e->getMessage());
							break; # no usable answer: the refund is recorded, the notification corrects it
						}

						if (trim((string)($state['by-request-sn'] ?? '')) === $serial && 'reversal' === trim((string)($state['transaction-type'] ?? ''))) {
							if ('approved' === ($state['status'] ?? ''))
								return true;

							if (in_array($state['status'] ?? '', [ 'declined', 'filtered', 'error' ], true))
								return new \WP_Error('payneteasy_refund', self::_T('Gateway declined the refund: %s', esc_html((string)($state['error-message'] ?? $state['status']))));
						}

						sleep(1);
					}

					$O->add_order_note(self::_T('Refund of %s accepted by the gateway, its result is not known yet. The refund is recorded; a later gateway answer corrects it.', ($amount ?? $O->get_total()).' '.$O->get_currency()));
				}

				return true;
			}
			catch (\Throwable $e) {
				if (!isset($O) || !($O instanceof \WC_Order))
					return new \WP_Error('payneteasy_refund', $e instanceof \Exception ? $e->getMessage() : self::_T('The refund could not be sent.'));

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

					$O->add_order_note(self::_T('The result of the refund of %s is not known: the gateway did not answer. Check the PaynetEasy account before refunding again.', ($amount ?? $O->get_total()).' '.$O->get_currency()));

					return new \WP_Error('payneteasy_refund', self::_T('The result of the refund is not known: the gateway did not answer. Check the PaynetEasy account before refunding again.'));
				}

				return new \WP_Error('payneteasy_refund', $e instanceof \Exception ? $e->getMessage() : self::_T('The refund could not be sent.'));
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
						$O->add_order_note(self::_T('Capture amount %s is not allowed: it must be more than zero and not more than the order total %s.', $amount, $O->get_total().' '.$O->get_currency()));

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
					$O->add_order_note(self::_T('Captured amount %s does not match the order total %s.', trim($Pr->amount.' '.$Pr->currency), $O->get_total().' '.$O->get_currency()));
					$O->update_status('on-hold');

					return true;
				}

				if ('capture/approved' == "$Pr" && $keep_status !== '') {
					// The merchant moved the order on: the status is kept, the payment is recorded
					$O->add_order_note(self::_T('Payment captured successfully.'));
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
						? self::_T('Payment captured successfully: %s.', $amount.' '.$O->get_currency())
						: self::_T('Payment captured successfully.'));
					$O->payment_complete();

					return true;
				}

				if ('capture' == $Pr->transaction_type && !$Pr->is_processing()) {
					// The order moved on by the merchant is not paid: it is held for a check
					if ($keep_status !== '')
						$O->update_status('on-hold', self::_T('Gateway declined the capture: %s', "$Pr"));
					else
						$O->add_order_note(self::_T('Gateway declined the capture: %s', "$Pr"));

					return false;
				}

				// No result yet: the gateway notification completes the order. An order the
				// merchant has moved on is held until the capture is known to be made.
				if ($keep_status !== '')
					$O->update_status('on-hold', self::_T('Capture sent to the gateway, its result is not known yet.'));
				else
					$O->add_order_note(self::_T('Capture sent to the gateway, its result is not known yet.'));

				return true;
			}
			catch (\Throwable $e) {
				if ($keep_status === '') {
					if (!($e instanceof PneException) && !($e instanceof WC_Payneteasy_LockException))
						$O->add_order_note(self::_T('The capture could not be completed, check the payment: %s', $e->getMessage()));

					return $e instanceof PneException && 'paid' == $this->order_exception_note($O, $e, self::DO_RECHECK_STATUS);
				}

				// The order was moved on by the merchant: what the gateway says now decides
				if ($e instanceof PneException)
					$this->order_exception_note($O, $e);

				try {
					$Pr = $e instanceof WC_Payneteasy_LockException ? null : $this->check_PaymentStatus($O);
				}
				catch (\Throwable $ignored) {
					$Pr = null;
				}

				if ($Pr && 'capture/approved' == "$Pr" && $this->OrderStatus->is_captured_in_full($O, $Pr)) {
					$O->add_order_note(self::_T('Payment captured successfully.'));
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
					$O->update_status('on-hold', self::_T($Pr && !$Pr->is_processing() && 'capture' == $Pr->transaction_type
						? 'The capture was not made, check the payment.'
						: 'The result of the capture is not known, check the payment.'));

				return false;
			}
		}

		// The text shown outside the admin area. The details of a gateway or network error
		// (gateway answer, host names) go to the log and the order notes only.
		private function customer_text(\Throwable $e, string $neutral): string
			{ return self::_T($neutral); }

		private function order($order_id=null): object {
			if (empty($order_id))
				throw new \Exception(self::_T('Order ID is empty.'));

			if (!ctype_digit($order_id = (string)$order_id))
				throw new \Exception(self::_T('Order ID is invalid: %s', $order_id));

			if ($O = wc_get_order($order_id))
				return $O;
			else
				throw new \Exception(self::_T('Order #%d not found.', $order_id));
		}

		// Per-order lock for the customer return and the webhook, held until the end of the request.
		private function lock_order($order_id): void {
			global $wpdb;

			if (!ctype_digit($order_id = (string)$order_id))
				return; # order() reports the invalid id

			$name = 'pne_'.md5(DB_NAME.$wpdb->prefix.(int)$order_id); # lock names are server-wide

			if ('1' !== (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT)))
				throw new WC_Payneteasy_LockException(self::_T('Order #%d is being processed, try again later.', $order_id));

			// Another request may have changed the order while this one waited: the copies of
			// the order kept in this process are dropped, the next read comes from the database
			self::forget_order((int)$order_id);

			// The handlers end with exit/wp_die: release the lock on shutdown
			register_shutdown_function(fn() => $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)));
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

		// The page asks the gateway again in a few seconds; after TICKER_LIMIT pages it stops and shows the
		// "result not known" text with a link to check again by hand
		private function ticker_html(object $O, int $n = 0): string {
			$url = $this->return_url($O).'&n='.(min(max($n, 0), self::TICKER_LIMIT) + 1);

			if ($n >= self::TICKER_LIMIT)
				return '<div style="width: 100%; text-align: center"><p>'.esc_html(self::_T(self::TEXT_UNKNOWN)).'</p>'
					.'<p><a href="'.esc_url($this->return_url($O)).'">'.esc_html(self::_T('Check status')).'</a></p></div>';

			ob_start();

			?>
			<div style="width: 100%; text-align: center"><div><h1>Your payment is being processed.</h1></div>
			<div><a href="<?= esc_url($url) ?>" id="ticker">Check status</a></div></div>
			<script>let t_el = document.getElementById("ticker");let t_s=t_el.innerHTML,t_pos=0,t_iv=setInterval(() => {
				if (++t_pos <= t_s.length) { if (t_s[t_pos] == " ") t_pos++; t_el.innerHTML = "<span style='color:#09C'>"+t_s.slice(0, t_pos)+"</span>"+t_s.slice(t_pos) }
				else { clearInterval(t_iv); t_el.click() } }, 300)</script>
			<?php

			return ob_get_clean();
		}

		# themes without classic header.php/footer.php (all block/FSE themes) fall back to a deprecated ~2005 core template if wrapped, so only wrap when the theme actually provides both
		private function print_page(string $content): void {
			if ((file_exists(get_stylesheet_directory().'/header.php') || file_exists(get_template_directory().'/header.php'))
					&& (file_exists(get_stylesheet_directory().'/footer.php') || file_exists(get_template_directory().'/footer.php'))) {
				get_header();
				print($content);
				get_footer();
			}
			else
				print('<!DOCTYPE html><html><head><meta charset="'.esc_attr(get_bloginfo('charset')).'"><title>'.esc_html(get_bloginfo('name')).'</title></head><body>'.$content.'</body></html>');
		}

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
					$O->add_order_note(self::_T('The gateway has a payment %s with the number of this order, but it is not the card payment of this order without an answer (operation, amount, currency or time differ). It is not attached: check it in the PaynetEasy account.', $paynet_id));
					$O->update_meta_data('_payneteasy_lookup_noted', array_merge($noted, [ $paynet_id ]));
					$O->save();
				}
				return false;
			}

			$O->set_transaction_id($paynet_id);
			$O->update_meta_data('_payneteasy_attempt', $paynet_id);
			$O->delete_meta_data('_payneteasy_unknown_until');
			$O->add_order_note(self::_T('The card payment %s, whose request got no answer, was found in the PaynetEasy gateway and attached to the order.', $paynet_id));
			$O->save();

			return true;
		}

		private function make_sale(object $O): array {
			[ $order_id, $email, $total, $return_url ] = [ $O->get_id(), $O->get_billing_email(), $O->get_total(), $this->return_url($O) ];

			$this->sale_answered = false;
			$response = $this->Api->sale([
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
				'ipaddress' => PneApi::is_debug_mode() ? '127.0.0.1' : $_SERVER['REMOTE_ADDR'],
				// WordPress adds slashes to the request data: the gateway gets the data as typed
				'cvv2' => self::posted('cvv2'),
				'ssn' => self::posted('ssn'),
				'credit_card_number' => preg_replace('/\D+/', '', self::posted('credit_card_number')),
				'card_printed_name' => self::posted('card_printed_name'),
				'expire_month' => self::posted('expire_month'),
				'expire_year' => self::posted('expire_year'),
				'first_name' => $O->get_shipping_first_name() ?: $O->get_billing_first_name(),
				'last_name'  => $O->get_shipping_last_name() ?: $O->get_billing_last_name(),
				'redirect_url' => $return_url,
				'notify_url' => $this->Cfg->IS_SSN_REQUIRED ? $this->notify_url : '',
				'server_callback_url' => home_url('?wc-api=wc_payneteasy_webhook') ]);

			// The gateway answered the sale: a failure from here on may follow a charge
			$this->sale_answered = true;

			// A card sale answer without a gateway id: the sale may have been made, its result is not known
			if (!$this->Cfg->IS_FORM && !preg_match('/^[1-9][0-9]{0,18}$/', trim((string)($response['paynet-order-id'] ?? ''))))
				throw new WC_Payneteasy_UnknownResult('The answer to the card sale has no gateway id');

			$this->sale_id = trim((string)$response['paynet-order-id']);
			$O->set_transaction_id($response['paynet-order-id']);
			// The attempt of this module: the transaction id of the order may come from another method
			$O->update_meta_data('_payneteasy_attempt', (string)$response['paynet-order-id']);
			// The form of the attempt, with the amount it was created for
			$O->update_meta_data('_payneteasy_form', isset($response['redirect-url']) ? [ 'id' => (string)$response['paynet-order-id'],
				'url' => (string)$response['redirect-url'], 'amount' => (string)$total, 'currency' => $O->get_currency() ] : []);
			$O->save();
			// The attempt is saved: from here on it is checked by its id
			$this->sale_saved = true;

			return $response;
		}

		private static function posted(string $key): string
			{ return is_scalar($v = $_POST[$key] ?? '') ? trim(wp_unslash((string)$v)) : ''; }

		private function check_PaymentStatus(object $O, $paynet_id = null): Payneteasy_PaymentStatus {
			$paynet_id = (string)($paynet_id ?: $this->paynet_id($O));
			$response = $this->Api->status([ 'client_orderid' => $O->get_id(), 'orderid' => $paynet_id ]);

			// The gateway answers for any transaction id: only an answer that names this
			// order and this payment is used, otherwise the order is not changed
			if (trim((string)($response['merchant-order-id'] ?? '')) !== (string)$O->get_id()
					|| trim((string)($response['paynet-order-id'] ?? '')) !== $paynet_id)
				throw new WC_Payneteasy_StatusMismatch(self::_T('Gateway status does not match the order.'));

			return new Payneteasy_PaymentStatus($response);
		}

		private function paynet_id(object $O): string
			{ return (string)$O->get_transaction_id(); }

		private function order_exception_note(object $O, PneException $e, string $extra_action=''): string {
			$O->add_order_note(self::_T('Payneteasy gateway error #%d: %s', $e->getCode(), $e->getMessage()));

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

		private static function admin_notice(string $message, ...$args): void
			{ update_option('pne_admin_notice_info', [ 'success', self::_T($message, ...$args) ]); }
	}

	class WC_Payneteasy_SettingsForm { use PneString;
		public static function init(PneConfig $Cfg): array {
			$endpointid_label = $Cfg->IS_MULTICURR ? 'Endpoint Group ID' : 'Endpoint ID';

			$form_fields = [
				[ 'enabled?', 'Enable/Disable', null, 'Enable Payment system Payneteasy' ],
				[ 'title', 'Title', 'This controls the title which the user sees during checkout' ],
				[ 'description', 'Customer Message', 'The message which you want it to appear to the customer in the checkout page' ],
				[ 'IS_LIVE?', 'Live mode', [ 'Sandbox mode is on', 'Live mode is on' ], 'Enable live mode' ],
				[ 'IS_MULTICURR?', 'Multiple currencies', [ 'Single currency mode', 'Multicurrency mode' ], 'Support multiple currencies' ],
				[ 'SANDBOX_URL*', 'Gateway url (SANDBOX)', 'Sandbox\'s API URL, e.g. https://sandbox.payneteasy.com/paynet', null, 'Enter sandbox url' ],
				[ 'SANDBOX_END_POINT*',
					[ '<span class="pne-is-multi pne-endpointid-label">%s</span>', $endpointid_label ],
					[ '<span class="pne-endpointid-label">%s</span>', "Sandbox's $endpointid_label is required to call the API" ], null, 'Enter sandbox Endpoint ID or Endpoint Group ID' ],
				[ 'SANDBOX_LOGIN*', 'Login', 'Sandbox\'s Login is required to call the API', null, 'Enter sandbox Login' ],
				[ 'SANDBOX_CONTROL_KEY*', 'Control key', 'Sandbox\'s Control key is required to call the API', null, 'Enter sandbox Control key' ],
				[ 'LIVE_URL*', 'Gateway url (LIVE)', 'Merchant\'s API URL, e.g. https://gate.payneteasy.com/paynet', null, 'Enter live url' ],
				[ 'LIVE_END_POINT*',
					[ '<span class="pne-is-multi pne-endpointid-label">%s</span>', $endpointid_label ],
					[ '<span class="pne-endpointid-label">%s</span>', "Merchant's $endpointid_label is required to call the API" ], null, 'Enter live Endpoint ID or Endpoint Group ID' ],
				[ 'LIVE_LOGIN*', 'Login', 'Merchant\'s Login is required to call the API', null, 'Enter live Login' ],
				[ 'LIVE_CONTROL_KEY*', 'Control key', 'Merchant\'s Control key is required to call the API', null, 'Enter live Control key' ],
				[ 'IS_FORM?', 'Integration method', [ 'Direct mode', 'Form mode' ], 'Enable form mode' ],
				[ 'IS_PREAUTH?', 'Authorize only', [ 'Sale mode', 'Preauth + capture mode' ], 'Enable two-stage payments (preauth + capture)', null, 'IS_CAPTURE_MANUAL' ],
				[ 'IS_CAPTURE_MANUAL?', 'Manual capture', [ 'Automatic capture', 'Manual capture' ], 'Enable manual capture' ],
				[ 'IS_SSN_REQUIRED?', 'Require CPF', [ 'CPF is not required', 'Show CPF input field at checkout page' ], 'Require Document Number (CPF)', null, 'notify_url' ],
				[ 'notify_url', 'Notify url', 'Notify gate url', null, 'Enter notify gate url' ],
				[ 'maintenance' ],
				[ 'delete_data_on_uninstall?', 'Remove data on uninstall', 'Requires define(\'WC_PAYNETEASY_UNINSTALL_DATA\', true) in wp-config.php', 'Delete plugin settings and logs' ] ];

			if (PneApi::is_debug_mode())
				array_push($form_fields,
					[ 'debug' ],
					[ 'IS_DEBUG_TRACE?', 'Trace requests', 'Write requests and responses trace to server errorlog' ],
					[ 'IS_DEBUG_FAKE?', 'Fake requests', 'Countermands responses trace', 'Imitate server requests and responses' ]);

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
					$field['custom_attributes'] = [ 'data-pne-stored' => '1' ];
			}
			elseif (isset($dependant))
				$field['custom_attributes'] = [ 'data-toggle-dependant' => $dependant ];

			if (count($def) == 1)
				[ $type, $title, $field['class'] ] = [ 'title', ucfirst($key), 'pne-section-title' ];
			elseif ('?' == substr($key, -1)) {
				[ $type, $key, $field['default'] ] = [ 'checkbox', chop($key, '?'), 'no' ];
				if (is_array($descr)) {
					[ $off, $on ] = $Cfg->$key ? [ ' hidden', '' ] : [ '', ' hidden' ];
					$descr = [ "<span{$off} id=\"pne-{$key}-desc-off\">%s</span><span{$on} id=\"pne-{$key}-desc-on\">%s</span>", ...$descr ];
				}
				elseif (!isset($label))
					[ $label, $descr ] = [ $descr, null ];
			}
			elseif ('description' == $key)
				[ $type, $field['default'] ] = [ 'textarea', self::_T('Pay with Payneteasy payment') ];
			elseif ('_CONTROL_KEY' === substr($key, -12))
				[ $type, $placeholder ] = [ 'password', '' !== trim((string)$Cfg->$key) ? 'Saved; enter a new key to change it' : $placeholder ];
			else
				$type = 'text';

			return [ $key => array_filter(array_merge($field,
				[ 'type' => $type, 'title' => self::_U($title), 'label' => self::_U($label), 'description' => self::_U($descr), 'placeholder' => self::_U($placeholder) ])) ];
		}

		private static function _U($arg): ?string {
			if (is_array($arg)) {
				$mask = array_shift($arg);
				return sprintf($mask, ...array_map(fn($s) => self::_T($s), $arg));
			}

			return isset($arg) ? self::_T($arg) : null;
		}
	}

	class WC_Payneteasy_CheckoutForm { use PneString;
		public const LABELS = [
			'credit_card_number' => 'Card Number',
			'cvv2'               => 'CVC',
			'expire_month'       => 'Expiry month',
			'expire_year'        => 'Expiry year',
			'card_printed_name'  => 'Printed name',
			'ssn'                => 'Document Number (CPF)' ];

		public static function show(string $id, string $description, PneConfig $Cfg): void {
			if (!empty($description))
				echo wpautop(wptexturize($description));

			echo '<fieldset id="wc-'.esc_attr($id).'-cc-form" class="wc-credit-card-form wc-payment-form" style="background:transparent">';
			do_action('woocommerce_credit_card_form_start', $id);

			[ $cc, $year, $mon, $name ] = $Cfg->IS_LIVE
				? [ '', '', '', '' ]
				: WC_Payneteasy::test_card();

			if ($Cfg->IS_FORM) {
				if ($Cfg->IS_SSN_REQUIRED)
					echo self::payment_form_field('ssn', [ 'autocomplete' => 'off' ]);
			}
			else {
				$months = array_combine($mm = array_map(fn($n) => sprintf('%02d', $n), range(1, 12)), $mm);
				$years = array_combine($yy = array_map('strval', range(date('Y'), date('Y')+15)), $yy);

				echo self::payment_form_row(
						self::payment_form_field('credit_card_number', [ 'autocomplete' => 'cc-number', 'custom_attributes' => [ 'inputmode' => 'numeric' ] ], $cc),
						self::payment_form_field('cvv2', [ 'autocomplete' => 'off', 'minlength' => 3, 'maxlength' => 4 ], '', 'password'))
					.self::payment_form_row(
						self::payment_form_field('expire_month', [ 'options' => ['' => 'MM'] + $months, 'input_class' => ['input-text'] ], "$mon"),
						self::payment_form_field('expire_year', [ 'options' => ['' => 'YYYY'] + $years, 'input_class' => ['input-text'] ], "$year"))
					.self::payment_form_field('card_printed_name', [ 'autocomplete' => 'cc-name', 'placeholder' => 'Printed name' ], $name);

				if ($Cfg->IS_SSN_REQUIRED)
					echo self::payment_form_field('ssn', [ 'autocomplete' => 'off' ]);
			}

			do_action('woocommerce_credit_card_form_end', $id);
			echo '<div class="clear"></div></fieldset>';
		}

		private static function payment_form_row(string ...$fields): string
			{ return '<div>'.implode('', $fields).'</div>'; }

		private static function payment_form_field(string $key, array $extra, string $value='', string $type='text'): string {
			return woocommerce_form_field($key, array_merge([
				'type' => isset($extra['options']) ? 'select' : $type,
				'label' => self::_T(self::LABELS[$key]),
				'class' => ['form-row-wide'],
				'return' => true,
				'required' => true ], $extra), $value);
		}
	}

	class WC_Payneteasy_OrderStatusExpander {
		private const CUSTOM_STATUSES = [ 'wc-chargeback' => 'Chargeback', 'wc-authorized' => 'Authorized', 'wc-void' => 'Voided', 'wc-paid' => 'Paid' ];

		public static function hook_order_statuses(array $statuses): array
			{ return array_merge($statuses, array_map(fn($label) => _x($label, 'Order status', 'woocommerce'), self::CUSTOM_STATUSES)); }

		public static function hook_register_custom_statuses(array $statuses): array {
			return array_merge($statuses, array_map(fn($label) => [
				'public' => false,
				'exclude_from_search' => false,
				'show_in_admin_all_list' => true,
				'show_in_admin_status_list' => true,
				'label' => _x($label, 'Order status', PNE_PLUGIN_SLUG),
				'label_count' => _n_noop("$label <span class=\"count\">(%s)</span>", "$label <span class=\"count\">(%s)</span>", PNE_PLUGIN_SLUG) ],
			self::CUSTOM_STATUSES));
		}

		public static function hook_paid_statuses(array $statuses): array
			{ return array_merge($statuses, ['paid']); }

		public static function hook_payment_complete_from(array $statuses, $order = null): array
			{ return $order && PNE_PLUGIN_ID == $order->get_payment_method() ? array_merge($statuses, ['paid']) : $statuses; }

		public static function hook_payment_complete_to(string $status, $order_id = null, $order = null): string
			{ return $order && PNE_PLUGIN_ID == $order->get_payment_method() ? 'paid' : $status; }

		public static function hook_email_paid($order_id, $order): void {
			// The email class may be removed by a filter or another plugin
			if ($Email = WC()->mailer()->get_emails()['WC_Email_Customer_Processing_Order'] ?? null)
				$Email->trigger($order_id, $order);
		}
	}

	class WC_Payneteasy_OrderStatusHandler { use PneString;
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
					$O->add_order_note(self::_T('Gateway approved payment %s for the cancelled order. Check the order and refund the payment if needed.', $paynet_id));
					$O->update_meta_data('_payneteasy_late_payment', $paynet_id);
					$O->save();
				}

				return $O->get_status();
			}

			// A capture reported for an order the merchant has refunded, cancelled or failed
			// does not reopen it: the merchant gets a note, once per payment
			if (!$force && 'capture' === (string)$Pr->transaction_type && 'paid' == $action && in_array($O->get_status(), [ 'refunded', 'cancelled', 'failed' ], true)) {
				if ($O->get_meta('_payneteasy_late_capture') !== ($paynet_id = (string)$Pr->paynet_order_id)) {
					$O->add_order_note(self::_T('Gateway reports a captured payment %s for the order in status "%s". The order is not changed: check the payment.', $paynet_id, $O->get_status()));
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
					$O->add_order_note(self::_T('Captured amount %s does not match the order total %s.', trim($Pr->amount.' '.$Pr->currency), $O->get_total().' '.$O->get_currency()));
					$O->update_status('on-hold');
				}

				return 'on-hold';
			}

			if ($is_payment && in_array($action, [ 'paid', 'authorized' ], true) && !$this->is_paid_in_full($O, $Pr)) {
				if ($O->get_status() != 'on-hold') {
					$O->add_order_note(self::_T('Paid amount %s does not match the order total %s.', trim($Pr->amount.' '.$Pr->currency), $O->get_total().' '.$O->get_currency()));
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
								$O->add_order_note(self::_T('Gateway declined the reversal, local refund of %s removed.', $Refund->get_amount()));
								$Refund->delete(true);

								if ($O->get_status() == 'refunded') # full refunds only
									$O->update_status('paid', self::_T('Order status restored, the gateway declined the reversal.'));

								break;
							}
					}
					elseif ($make_notes && !is_numeric($total))
						$O->add_order_note(self::_T('Gateway declined a reversal: %s. Check the refunds of the order.', "$Pr"));

					return $O->get_status();

				case '!capture_rejected':
					// A declined capture of an order the merchant has already moved on: held for a check
					if (in_array($O->get_status(), [ 'processing', 'completed', 'paid' ], true) && !$O->get_date_paid())
						$O->update_status('on-hold', self::_T('Gateway declined the capture: %s', "$Pr"));

					return $O->get_status();

				case '!refund_pending':
				case '!cancel_rejected':
				case '!void_rejected':
				case '!chargeback_rejected':
					return $O->get_status();

				case '!on-hold':
					if ($make_notes)
						$O->add_order_note(self::_T('Returned status: %s', "$Pr"));

					$action = 'on-hold';

					break;

				case 'refunded':
					// total-reversal-amount is the total refunded by the gateway; without it the
					// amount is not known and no local refund is created
					if (!is_numeric($total = trim((string)$Pr->total_reversal_amount))) {
						if ($make_notes)
							$O->add_order_note(self::_T('Gateway reported a reversal without its amount. Check the refunds of the order.'));

						return $O->get_status();
					}

					$delta = min(round((float)$total - $this->gateway_refunded($O), 2), round((float)$O->get_total() - (float)$O->get_total_refunded(), 2));

					if ($delta > 0 && !is_wp_error($Refund = wc_create_refund([ 'order_id' => $O->get_id(), 'amount' => $delta, 'reason' => self::_T('Reversal reported by gateway.') ]))) {
						$Refund->update_meta_data('_payneteasy_gateway', '1');
						$Refund->save();
					}

					if ($O->get_total_refunded() < $O->get_total())
						$action = 'partially_refunded';
			}

			$map = [
				'on-hold'    => 'Payment is being processed.',
				'cancelled'  => 'Payment cancelled.',
				'void'       => 'Void of payment.',
				'refunded'   => 'Refund of payment.',
				'chargeback' => 'Chargeback of payment.',
				'unpaid'     => [ 'Payment not paid.', 'failed' ],
				'authorized' => [ 'Payment authorized, awaiting capture.', null, true ],
				'paid'       => [ 'Payment completed successfully.', null, true ],
				// A partial refund never changes the order status (a processing/completed order must not go back to paid): note only
				'partially_refunded' => [ 'Partial refund of payment.', $O->get_status(), null, true ] ];

			[ $text, $status, $extra_actions, $at_least ] = array_pad(is_array($map[$action]) ? $map[$action] : [$map[$action]], 4, null);

			if ($O->get_status() != ($set = $status ?? $action)) {
				$fn_upd = fn() => $O->update_status($set, self::_T($text));

				isset($extra_actions)
					? $this->{'extra_actions_for_'.$action}($O, $fn_upd, [ 'details' => $Pr->payment_details() ])
					: $fn_upd();
			}
			elseif (($at_least ?? false) && (string)$O->get_meta('_payneteasy_refund_noted') !== ($noted = (string)$O->get_total_refunded())) {
				// One note per refunded amount: repeated status checks add nothing
				$O->add_order_note(self::_T($text));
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
			{ return $this->response['transaction-type'].'/'.$this->response['status']; }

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

function hook_uninstall_wc_paynet_payment_gateway(): void {
	// Options of the plugin itself (not the settings): removed always
	delete_option('pne_admin_notice_info');
	delete_option('pne_log_viewer_per_page');
	delete_transient('pne_update_info');
	delete_transient('payneteasy/php-plugin-woocommerce'); # the cache of the self updater

	if ('yes' == (get_option('woocommerce_wc_payneteasy_settings')['delete_data_on_uninstall'] ?? '') && true === Payneteasy\def_val('WC_PAYNETEASY_UNINSTALL_DATA')) {
		// The log files of the plugin: their names start with its id (the suffix depends on the WooCommerce version)
		if (defined('WC_LOG_DIR') && is_dir(WC_LOG_DIR))
			foreach ((scandir(WC_LOG_DIR) ?: []) as $f)
				if (0 === strpos($f, PNE_PLUGIN_ID.'-') && '.log' === substr($f, -4))
					@unlink(WC_LOG_DIR.$f);

		delete_option('woocommerce_wc_payneteasy_settings');
	}
}

function hook_register_wc_payneteasy_blocks_support(): void {
	if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType') || class_exists('WC_Payneteasy_Blocks_Support'))
		return;

	final class WC_Payneteasy_Blocks_Support extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
		protected $name = PNE_PLUGIN_ID;

		public function initialize(): void
			{ $this->settings = get_option('woocommerce_wc_payneteasy_settings', []); }

		// As is_available() of the gateway: enabled, and the settings of the current mode are filled in
		public function is_active(): bool {
			$prefix = filter_var($this->get_setting('IS_LIVE', false), FILTER_VALIDATE_BOOLEAN) ? 'LIVE_' : 'SANDBOX_';
			$empty = array_filter([ 'URL', 'END_POINT', 'LOGIN', 'CONTROL_KEY' ], fn($k) => '' === trim((string)$this->get_setting($prefix.$k, '')));

			return filter_var($this->get_setting('enabled', false), FILTER_VALIDATE_BOOLEAN) && !$empty;
		}

		public function get_payment_method_script_handles(): array {
			wp_register_script('payneteasy-checkout', PNE_PLUGIN_URL.'assets/js/checkout.js', ['jquery'], PNE_PLUGIN_VERSION, true);
			wp_register_script('wc-payneteasy-blocks', PNE_PLUGIN_URL.'assets/js/blocks.js', ['wc-blocks-registry', 'wc-settings', 'wp-element', 'payneteasy-checkout'], PNE_PLUGIN_VERSION, true);
			return ['wc-payneteasy-blocks'];
		}

		public function get_payment_method_data(): array {
			return [
				'icon' => PNE_PLUGIN_URL.'assets/img/payneteasy.png',
				'title' => $this->get_setting('title'),
				'IS_FORM' => $this->get_setting('IS_FORM') == 'yes',
				'supports' => $this->get_supported_features(),
				'description' => $this->get_setting('description'),
				'IS_SSN_REQUIRED' => $this->get_setting('IS_SSN_REQUIRED') == 'yes',
				'testCard' => $this->get_setting('IS_LIVE') == 'yes' ? null : WC_Payneteasy::test_card('as hash') ];
		}
	}

	add_action('woocommerce_blocks_payment_method_type_registration', fn($registry) => $registry->register(new WC_Payneteasy_Blocks_Support()));
}
