<?php
/**
 * Input shared by the classic checkout and WooCommerce Store API.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Payneteasy\Gateway;

defined('ABSPATH') || exit;

final class Checkout {
	public static function available(PneConfig $config): bool {
		if (!$config->IS_FORM && !is_ssl())
			return false;
		$prefix = $config->IS_LIVE ? 'LIVE_' : 'SANDBOX_';
		foreach (['URL', 'END_POINT', 'LOGIN', 'CONTROL_KEY'] as $field) {
			if (trim((string)$config->{$prefix.$field}) === '')
				return false;
		}
		return true;
	}

	public static function ip(): string {
		$ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
			? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
		return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
	}

	private static function posted(array $post, string $name): string {
		// WooCommerce authenticates checkout/order-pay. Store API Legacy supplies payment_data here.
		// Each permitted field has a strict format check in errors() before sale.
		if (!isset($post[$name]) || !is_string($post[$name]))
			return '';
		return trim(wp_unslash($post[$name]));
	}

	public static function fields(PneConfig $config, array $post): array {
		$fields = [];
		if (!$config->IS_FORM) {
			foreach (['credit_card_number', 'card_printed_name', 'expire_month', 'expire_year', 'cvv2'] as $key)
				$fields[$key] = self::posted($post, $key);
			$fields['credit_card_number'] = str_replace([' ', '-'], '', $fields['credit_card_number']);
		}
		if ($config->IS_SSN_REQUIRED)
			$fields['ssn'] = str_replace(['.', '-'], '', self::posted($post, 'ssn'));
		return $fields;
	}

	public static function errors(PneConfig $config, array $post): array {
		$data = self::fields($config, $post);
		$errors = [];
		if (!$config->IS_FORM) {
			if (!is_ssl())
				$errors[] = __('Direct payments require HTTPS.', 'payneteasy-payment-gateway');
			if (!self::valid_card($data['credit_card_number']))
				$errors[] = __('Check the card number.', 'payneteasy-payment-gateway');
			if (!preg_match('/^[0-9]{3,4}$/D', $data['cvv2']))
				$errors[] = __('Check the card security code.', 'payneteasy-payment-gateway');
			if (!preg_match("/^\p{L}[\p{L}\p{M} .’'-]{0,99}$/uD", $data['card_printed_name']))
				$errors[] = __('Check the name on the card.', 'payneteasy-payment-gateway');
			if (!preg_match('/^(0[1-9]|1[0-2])$/D', $data['expire_month'])
				|| !preg_match('/^20[0-9]{2}$/D', $data['expire_year'])
				|| ($data['expire_year'].$data['expire_month']) < wp_date('Ym'))
				$errors[] = __('Check the expiry date.', 'payneteasy-payment-gateway');
		}
		if ($config->IS_SSN_REQUIRED && !preg_match('/^[0-9]{11}$/D', $data['ssn']))
			$errors[] = __('Enter an 11-digit CPF.', 'payneteasy-payment-gateway');
		return $errors;
	}

	private static function valid_card(string $digits): bool {
		if (!preg_match('/^[0-9]{13,19}$/D', $digits))
			return false;
		$sum = 0;
		$double = false;
		for ($i = strlen($digits) - 1; $i >= 0; --$i) {
			$digit = (int)$digits[$i] * ($double ? 2 : 1);
			$sum += $digit > 9 ? $digit - 9 : $digit;
			$double = !$double;
		}
		return $sum > 0 && $sum % 10 === 0;
	}
}
