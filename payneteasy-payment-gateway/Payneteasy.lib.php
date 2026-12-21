<?php
/**
 * PaynetEasy WooCommerce transport.
 *
 * @copyright 2007-2026 Payneteasy
 * @license MIT
 */
declare(strict_types=1);

namespace Payneteasy\Gateway;

defined('ABSPATH') || exit;

class PneException extends \Exception {}

class PneTransportException extends PneException {
	// WordPress cannot always determine whether the peer processed a failed request.
	public bool $request_left = true;
}

final class PneConfig {
	private $cfg = [
		'IS_LIVE'             => [ '0' ], # must be 1st for proper regex checks later
		'SANDBOX_URL'         => [ '', '|^https://(?:\\w+(?:-\\w+)*\\.)+\\w+/\\w+$|', 'Sandbox URL' ],
		'SANDBOX_END_POINT'   => [ '', '/^\d+$/', 'Sandbox Endpoint ID' ],
		'SANDBOX_LOGIN'       => [ '', '/^[a-z][\\w-]*\\w$/i', 'Sandbox Login' ],
		'SANDBOX_CONTROL_KEY' => [ '', '/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i', 'Sandbox Control key' ],
		'LIVE_URL'            => [ '', '|^https://(?:\\w+(?:-\\w+)*\\.)+\\w+/\\w+$|', 'Live URL' ],
		'LIVE_END_POINT'      => [ '', '/^\d+$/', 'Live Endpoint ID' ],
		'LIVE_LOGIN'          => [ '', '/^[a-z][\\w-]*\\w$/i', 'Live Login' ],
		'LIVE_CONTROL_KEY'    => [ '', '/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i', 'Live Control key' ],
		'IS_MULTICURR'        => [ '0' ],
		'IS_FORM'             => [ '0' ],
		'IS_PREAUTH'          => [ '0' ],
		'IS_CAPTURE_MANUAL'   => [ '0' ],
		'IS_SSN_REQUIRED'     => [ '0' ],
	];

	private function __construct() {}

	# config storage mostly handled by environment, so need only key fetches for mapping
	public static function fetchkey_only(callable $on_fetch_key): PneConfig {
		$new = new self();

		foreach (array_keys($new->cfg) as $k)
			$new->cfg[$k][0] = (string)$on_fetch_key($k);

		return $new;
	}
	public function __get(string $key) {
		$value = $this->cfg[$key][0] ?? '';
		return strpos($key, 'IS_') === 0 ? (bool)$value : $value;
	}

	// A value of either mode is checked when it is set: the mode may be switched in the same save.
	// An empty value fails only for the mode that is on.
	private function is_regex_check_failed(string $k, string $v, string $re, ?bool $live = null): bool {
		if ($v === '')
			return strstr($k, '_', true) == (($live ?? $this->IS_LIVE) ? 'LIVE' : 'SANDBOX');

		return !preg_match($re, $v);
	}

	// $live: the mode that is being saved, when it may differ from the loaded one
	public function value_error($k, $v, ?bool $live = null): string {
		if (isset($this->cfg[$k]) && null != ($re = ($this->cfg[$k][1] ?? null)))
			if ($this->is_regex_check_failed($k, $v, $re, $live))
				return $this->cfg[$k][2].' has invalid format';

		// The address of the gateway is a host name: an IP address in any notation (a host
		// of the local network) is refused
		if (in_array($k, [ 'SANDBOX_URL', 'LIVE_URL' ], true) && '' !== $v
				&& !preg_match('/\.[a-z][a-z0-9-]*$/i', (string)wp_parse_url($v, PHP_URL_HOST))) # the last label of a host name starts with a letter
			return $this->cfg[$k][2].' has invalid format';

		return '';
	}
}

final class PneApi {
	private const USERAGENT = 'Payneteasy-Client/2.0';
	private string $gate, $login, $control_key, $end_point;
	private bool $is_form, $is_multicurr, $is_preauth;

	public function __construct(PneConfig $Cfg) {
		[ $this->gate, $this->login, $this->control_key, $this->end_point ]
			= array_map(fn($k) => $Cfg->{($Cfg->IS_LIVE ? 'LIVE_' : 'SANDBOX_').$k}, ['URL','LOGIN','CONTROL_KEY','END_POINT']);
		[ $this->is_form, $this->is_multicurr, $this->is_preauth ] = [ $Cfg->IS_FORM, $Cfg->IS_MULTICURR, $Cfg->IS_PREAUTH ];
	}

	public static function log_error(string $message): void {
		wc_get_logger()->error($message, [ 'source' => PAYNETEASY_PLUGIN_ID ]);
	}

	public static function log_info(string $message): void {
		wc_get_logger()->info($message, [ 'source' => PAYNETEASY_PLUGIN_ID ]);
	}

	public function is_preauth(): bool
		{ return $this->is_preauth; }

	public function verify_callback_signature(array $params): bool {
		// Non-scalar values (control[]=x) are ignored: such a request is never valid
		[ $status, $orderid, $client_orderid, $control ] = array_map(fn($k) => is_scalar($v = $params[$k] ?? '') ? (string)$v : '', [ 'status', 'orderid', 'client_orderid', 'control' ]);

		return $this->control_key !== '' && hash_equals(sha1($status.$orderid.$client_orderid.$this->control_key), $control);
	}

	public function sale(array $data): array {
		$action = ($this->is_preauth ? 'preauth' : 'sale').($this->is_form ? '-form' : '');

		return $this->execute($action,
			$this->signed($data, $this->end_point.$data['client_orderid'].self::cents($data['amount']).$data['email'].$this->control_key, false));
	}

	public function return(array $data): array
		{ return $this->execute('return', $this->signed($data, $this->login.$data['client_orderid'].$data['orderid'].self::cents($data['amount']).$data['currency'].$this->control_key)); }

	public function capture(array $data): array {
		return $this->execute('capture', $this->signed($data,
			isset($data['amount']) ? $this->login.$data['client_orderid'].$data['orderid'].self::cents($data['amount']).$data['currency'].$this->control_key : null));
	}

	// An integer: a float product like 19.99 * 100 may print as 1998.9999999999998
	private static function cents($amount): string
		{ return (string)(int)round((float)$amount * 100); }

	public function status(array $data): array
		{ return $this->execute('status', $this->signed($data)); }

	# The sale of the order by the order number only (no gateway id)
	public function status_by_order(array $data): array
		{ return $this->execute('status', $this->signed($data, $this->login.$data['client_orderid'].$this->control_key)); }

	private function signed(array $data, ?string $str=null, bool $add_login=true): array {
		if ($add_login)
			$data['login'] = $this->login;

		return array_merge($data, ['control' => sha1($str ?? $this->login.$data['client_orderid'].$data['orderid'].$this->control_key)]);
	}

	private function execute(string $action, array $data): array {
		$url = $this->gate.'/api/v2/'.$action.($this->is_multicurr ? '/group/' : '/').$this->end_point;
		if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || !wp_parse_url($url, PHP_URL_HOST)
				|| (wp_parse_url($url, PHP_URL_PORT) ?? 443) !== 443 || !$this->control_key || !$this->end_point) {
			// Nothing is sent: the settings lack the gateway address, endpoint or key
			self::log_error(sprintf('PaynetEasy %s not sent: incomplete configuration.', $action));
			throw new PneException('Incomplete PaynetEasy configuration.');
		}

		// Never follow a redirect with a POST body containing payment data.
		$response = wp_safe_remote_post($url, [
			'timeout' => 30,
			'redirection' => 0,
			'sslverify' => true,
			'user-agent' => self::USERAGENT,
			'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
			'body' => http_build_query($data),
		]);
		$http = (int)wp_remote_retrieve_response_code($response);
		if (is_wp_error($response) || $http !== 200) {
			self::log_error(sprintf('PaynetEasy %s failed (HTTP %d).', $action, $http));
			// WordPress explicitly blocked the request, or the endpoint rejected it.
			// A generic http_request_failed, timeout, conflict or 5xx can follow a charge.
			$failure = new PneTransportException('Payment service unavailable.');
			if ((is_wp_error($response) && $response->get_error_code() === 'http_request_not_executed')
					|| in_array($http, [400, 401, 403, 404, 405, 413, 415, 422], true))
				$failure->request_left = false;
			throw $failure;
		}

		parse_str(wp_remote_retrieve_body($response), $result);
		array_walk($result, static function (&$value) {
			$value = is_string($value) ? rtrim($value) : '';
		});

		$type = $result['type'] ?? '';
		if (in_array($type, ['validation-error', 'error'], true)) {
			// A business refusal is different from a lost response. Never log raw gateway text.
			$code = (int)($result['error_code'] ?? $result['error-code'] ?? 0);
			self::log_error(sprintf('PaynetEasy %s refused (code %d).', $action, $code));
			throw new PneException('Gateway refused the request.', (int)$code);
		}
		$expected = $action === 'status' ? 'status-response' :
			(substr($action, -5) === '-form' ? 'async-form-response' : 'async-response');
		if ($type !== $expected) {
			throw new PneTransportException('Unrecognized payment response.');
		}
		if ($action !== 'status' && ($result['status'] ?? '') === 'error') {
			self::log_error(sprintf('PaynetEasy %s answered with status error.', $action));
			throw new PneException('Gateway refused the operation.');
		}
		return $result;
	}
}
