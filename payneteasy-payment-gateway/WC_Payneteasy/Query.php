<?php
/**
 * Read-only admin selectors and payment callback parameters.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Payneteasy\Gateway;

defined('ABSPATH') || exit;

final class Query {
	// Admin views require capabilities. Callbacks separately verify the order key
	// or gateway signature. Never repair malformed input into a valid identifier.
	public static function text(string $name): ?string {
		$value = filter_var(wp_unslash($_GET[$name] ?? ''), FILTER_VALIDATE_REGEXP, [
			'options' => ['regexp' => '/^[^\x00-\x20\x7f<>]{0,255}$/D'],
		]);
		return $value === false ? null : $value;
	}

	public static function number(string $name): int {
		$value = self::text($name);
		if ($value === null || !ctype_digit($value))
			return 0;
		return (int)filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
	}

	public static function notification(): ?array {
		$fields = [];
		foreach (['client_orderid', 'orderid', 'type', 'status', 'control'] as $name) {
			$value = self::text($name);
			if ($value === null || !preg_match('/^[a-zA-Z0-9_-]{0,64}$/D', $value))
				return null;
			$fields[$name] = $value;
		}
		return $fields;
	}
}
