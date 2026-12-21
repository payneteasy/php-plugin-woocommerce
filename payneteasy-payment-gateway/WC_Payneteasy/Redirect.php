<?php
/**
 * Browser handoff for a verified gateway response.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Payneteasy\Gateway;

defined('ABSPATH') || exit;

final class Redirect {
	public static function valid(string $url): bool {
		$parts = wp_parse_url($url);
		if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
				|| isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 443) !== 443
				|| preg_match('/[\x00-\x20\\\\]/', $url) || wp_sanitize_redirect($url) !== $url)
			return false;

		$host = strtolower($parts['host']);
		$options = get_option('woocommerce_wc_payneteasy_settings', []);
		$key = ($options['IS_LIVE'] ?? '') === 'yes' ? 'LIVE_URL' : 'SANDBOX_URL';
		$gateway = strtolower((string)wp_parse_url($options[$key] ?? '', PHP_URL_HOST));
		// Additional issuer or white-label domains are explicit merchant configuration.
		$hosts = apply_filters('payneteasy_payment_redirect_hosts', [$gateway, 'gate.payneteasy.com', 'sandbox.payneteasy.com']);
		return in_array($host, (array)$hosts, true);
	}

	// Only reconstruct a single POST form. Never run HTML or scripts from the response.
	public static function form(string $html): ?array {
		if ($html === '' || strlen($html) > 524288 || !class_exists('\DOMDocument'))
			return null;

		$doc = new \DOMDocument();
		if (!$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))
			return null;

		$forms = $doc->getElementsByTagName('form');
		if ($forms->length !== 1)
			return null;
		$form = $forms->item(0);
		$action = $form->getAttribute('action');
		if (strtolower($form->getAttribute('method')) !== 'post' || !self::valid($action))
			return null;

		$fields = [];
		foreach ($form->getElementsByTagName('input') as $input) {
			if (strtolower($input->getAttribute('type')) !== 'hidden')
				continue;
			$name = $input->getAttribute('name');
			if (!preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $name))
				return null;
			$fields[] = [$name, $input->getAttribute('value')];
		}
		return $fields ? [$action, $fields] : null;
	}

	public static function challenge(\WC_Order $order, string $url, string $html, string $back, int $step, int $limit): void {
		nocache_headers();
		header('Referrer-Policy: no-referrer');
		if (self::valid($url)) {
			$allow = static function ($hosts) use ($url) {
				$hosts[] = wp_parse_url($url, PHP_URL_HOST);
				return $hosts;
			};
			add_filter('allowed_redirect_hosts', $allow);
			try {
				$sent = wp_safe_redirect($url);
			} finally {
				remove_filter('allowed_redirect_hosts', $allow);
			}
			if ($sent)
				exit;
		}

		$form = self::form($html);
		$blocked = !$form && ($url !== '' || $html !== '');
		if ($blocked && $order->get_meta('_payneteasy_blocked_challenge') !== $order->get_transaction_id()) {
			$order->add_order_note(__('Payment verification could not open the issuer page. Check the approved HTTPS hosts, PHP DOM support and verification format with the provider.', 'payneteasy-payment-gateway'));
			$order->update_meta_data('_payneteasy_blocked_challenge', $order->get_transaction_id());
			$order->save_meta_data();
		}
		$wait = !$form && !$blocked && $step < $limit;
		$next = $wait ? add_query_arg('n', $step + 1, $back) : $back;
		// The wc-api response deliberately does not render theme or third-party scripts.
		header('Content-Type: text/html; charset=UTF-8');
		echo '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<title>'.esc_html__('Payment verification', 'payneteasy-payment-gateway').'</title></head><body><main>';
		if ($form) {
			echo '<form id="payneteasy-challenge" method="post" action="'.esc_url($form[0]).'">';
			foreach ($form[1] as [$name, $value])
				echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
			echo '<button type="submit">'.esc_html__('Continue verification', 'payneteasy-payment-gateway').'</button></form>';
		} else {
			echo '<p>'.($wait ? esc_html__('Your payment is being processed.', 'payneteasy-payment-gateway')
				: esc_html__('Payment is not confirmed. Do not pay again. Contact the store if you cannot complete verification.', 'payneteasy-payment-gateway')).'</p>';
			echo '<a id="payneteasy-status" data-wait="'.(int)$wait.'" href="'.esc_url($next).'">'.esc_html__('Check status', 'payneteasy-payment-gateway').'</a>';
		}
		echo '</main>';
		if ($form || $wait) {
			wp_enqueue_script('payneteasy-challenge', PAYNETEASY_PLUGIN_URL.'assets/js/challenge.js', [], PAYNETEASY_PLUGIN_VERSION, false);
			wp_print_scripts(['payneteasy-challenge']);
		}
		echo '</body></html>';
		exit;
	}
}
