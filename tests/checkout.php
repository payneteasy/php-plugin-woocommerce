<?php
// Run with wp eval-file on a disposable, offline WordPress installation.
use Payneteasy\Gateway\Redirect;
use Payneteasy\Gateway\Query;

if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
	|| !defined('WP_HTTP_BLOCK_EXTERNAL') || !WP_HTTP_BLOCK_EXTERNAL) {
	throw new RuntimeException('Requires a local, offline WP-CLI test site.');
}

$check = static function ($condition, $case) {
	if (!$condition)
		throw new RuntimeException($case);
	echo "PASS $case\n";
};
$originalQuery = $_GET;
$_GET = ['orderId' => '42', 'key' => 'wc_order_abc123', 'n' => '3'];
$check(Query::number('orderId') === 42 && Query::number('n') === 3 && Query::text('key') === 'wc_order_abc123', 'Return parameters');
foreach (['-3', '+2', '1e3', '1.1', '12 ', str_repeat('9', 26), ['1']] as $invalid) {
	$_GET['orderId'] = $invalid;
	$check(Query::number('orderId') === 0, 'Reject invalid order ID');
}
$_GET = ['client_orderid' => '42', 'orderid' => '71', 'type' => 'sale', 'status' => 'approved', 'control' => str_repeat('a', 40)];
$check(Query::notification() === $_GET, 'Keep callback fields unchanged');
foreach ([['approved'], 'approved ', 'ap<em>proved', "approved\n", str_repeat('a', 65)] as $invalid) {
	$_GET['status'] = $invalid;
	$check(Query::notification() === null, 'Reject malformed callback field');
}
$_GET = $originalQuery;

$seed = [
	'enabled' => 'yes', 'IS_FORM' => 'no', 'IS_LIVE' => 'no', 'IS_SSN_REQUIRED' => 'no',
	'SANDBOX_URL' => 'https://example.invalid/paynet', 'SANDBOX_LOGIN' => 'offline',
	'SANDBOX_END_POINT' => '123', 'SANDBOX_CONTROL_KEY' => 'local-only',
];
add_filter('pre_option_woocommerce_wc_payneteasy_settings', static function () use (&$seed) {
	return $seed;
});
add_filter('pre_wp_mail', '__return_true');
$requests = [];
/** @var WP_Error|array{int,array} $mock */
$mock = new WP_Error('unexpected_request');
$lastRequest = static function () use (&$requests) {
	if (!$requests)
		throw new RuntimeException('Expected an HTTP request');
	return $requests[array_key_last($requests)];
};
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$requests, &$mock) {
	if (strpos($url, 'https://example.invalid/paynet/api/v2/') !== 0)
		return new WP_Error('offline');
	parse_str($args['body'], $body);
	$requests[] = [$url, $args, $body];
	if ($mock instanceof WP_Error)
		return $mock;
	return ['headers' => [], 'response' => ['code' => $mock[0], 'message' => 'Fixture'], 'body' => http_build_query($mock[1])];
}, PHP_INT_MAX, 3);

if (!WC()->session)
	WC()->initialize_session();
$makeOrder = static function () {
	$order = wc_create_order();
	if (!($order instanceof WC_Order))
		throw new RuntimeException('Could not create fixture order');
	$order->set_payment_method('wc_payneteasy');
	$order->set_billing_email('local@example.invalid');
	$order->set_total('19.99');
	$order->save();
	return $order->get_id();
};
$seed['enabled'] = 'no';
$disabled = new Payneteasy_Gateway();
$check($disabled->process_payment($makeOrder())['result'] === 'failure' && !$requests, 'Disabled gateway cannot start payments');
$seed['enabled'] = 'yes';
$direct = new Payneteasy_Gateway();
$blocks = new Payneteasy_Blocks_Support();
$blocks->initialize();
$check($direct->get_option_key() === 'woocommerce_wc_payneteasy_settings', '1.x option key');
$_SERVER['HTTPS'] = 'off';
$check(!$direct->is_available() && !$blocks->is_active(), 'Direct requires HTTPS in both checkouts');
$_SERVER['HTTPS'] = 'on';
$check($direct->is_available() && $blocks->is_active(), 'Direct available on HTTPS');
ob_start();
$direct->payment_fields();
$html = ob_get_clean();
$card = ['credit_card_number' => '4444 5555 6666 1111', 'card_printed_name' => 'Test Name',
	'expire_month' => '12', 'expire_year' => (string)(wp_date('Y') + 2), 'cvv2' => '123'];
foreach (array_keys($card) as $key)
	$check(strpos($html, 'name="' . $key . '"') !== false, 'Classic field ' . $key);
foreach (['credit_card_number' => '4111111111111112', 'card_printed_name' => [], 'cvv2' => '12x',
	'expire_month' => '13', 'expire_year' => '2001'] as $name => $bad) {
	wc_clear_notices();
	$_POST = [$name => $bad] + $card;
	$check(!$direct->validate_fields() && wc_notice_count('error') > 0, 'Reject invalid ' . $name);
}
wc_clear_notices();
$_POST = $card + ['ssn' => '12345678901'];
$check($direct->validate_fields(), 'Sandbox test card');
$mock = [200, ['type' => 'async-response', 'paynet-order-id' => '101']];
$id = $makeOrder();
$result = $direct->process_payment($id);
$check($result['result'] === 'success' && wc_get_order($id)->get_transaction_id() === '101', 'Direct sale saved');
[$url, $args, $body] = $lastRequest();
$check(substr($url, -9) === '/sale/123' && $args['sslverify'] && $args['reject_unsafe_urls'] && !$args['redirection'], 'HTTPS transport');
$check($body['credit_card_number'] === '4444555566661111' && !isset($body['ssn']), 'Direct field selection');
$check(strpos(wp_json_encode(wc_get_order($id)->get_meta_data()), $body['credit_card_number']) === false, 'No full PAN in order meta');

$requests = [];
$mock = [200, ['type' => 'status-response', 'paynet-order-id' => '101', 'merchant-order-id' => $id,
	'transaction-type' => 'sale', 'status' => 'processing']];
$check($direct->process_payment($id)['result'] === 'success' && count($requests) === 1
	&& strpos($requests[0][0], '/status/') !== false, 'Open payment reused without another sale');
$mock[1]['merchant-order-id'] = $id + 1;
$check($direct->process_payment($id)['result'] === 'failure' && wc_get_order($id)->get_transaction_id() === '101', 'Status for a different order rejected');
$mock[1]['merchant-order-id'] = $id;
unset($mock[1]['status']);
$check($direct->process_payment($id)['result'] === 'failure' && wc_get_order($id)->get_status() === 'pending', 'Incomplete status cannot fail the order');

// A confirmed refusal may omit the transaction type. A status check alone never creates a sale.
$mock[1]['status'] = 'error';
unset($mock[1]['transaction-type']);
$requests = [];
$statusCheck = new ReflectionMethod($direct, 'check_PaymentStatus');
if (PHP_VERSION_ID < 80100)
	$statusCheck->setAccessible(true);
$declined = wc_get_order($id);
$status = $statusCheck->invoke($direct, $declined);
(new Payneteasy_OrderStatusHandler())->set($declined, $status);
$check(wc_get_order($id)->get_status() === 'failed' && count($requests) === 1
	&& strpos($requests[0][0], '/status/') !== false, 'Final refusal without transaction type');

foreach ([new WP_Error('timeout'), [408, []], [409, []], [503, []], [200, []], [200, ['type' => 'async-response']]] as $i => $failure) {
	$mock = $failure;
	$id = $makeOrder();
	$result = $direct->process_payment($id);
	$check($result['result'] === 'failure' && wc_get_order($id)->get_meta('_payneteasy_unknown_until') > time(), 'Uncertain sale ' . $i);
	$requests = [];
	$mock = new WP_Error('offline');
	$direct->process_payment($id);
	$check(count($requests) === 1 && strpos($requests[0][0], '/status/') !== false, 'Retry only checks status ' . $i);
}
foreach ([[200, ['type' => 'validation-error', 'error-code' => '1']], [404, []], new WP_Error('http_request_not_executed')] as $i => $refusal) {
	$mock = $refusal;
	$id = $makeOrder();
	$result = $direct->process_payment($id);
	$check($result['result'] === 'failure' && !wc_get_order($id)->get_meta('_payneteasy_unknown_until'), 'Explicit refusal or blocked request ' . $i);
}

$seed['IS_PREAUTH'] = 'yes';
$seed['IS_MULTICURR'] = 'yes';
$preauth = new Payneteasy_Gateway();
$mock = [200, ['type' => 'async-response', 'paynet-order-id' => '103']];
$check($preauth->process_payment($makeOrder())['result'] === 'success'
	&& strpos($lastRequest()[0], '/preauth/group/123') !== false, 'Preauthorization via endpoint group');
$seed['IS_PREAUTH'] = 'no';
$seed['IS_MULTICURR'] = 'no';
$seed['IS_FORM'] = 'yes';
$seed['IS_SSN_REQUIRED'] = 'yes';
$form = new Payneteasy_Gateway();
$blocks->initialize();
$check($blocks->is_active() && $blocks->get_payment_method_data()['testCard'] === null, 'Hosted form has no test card');
$_POST['ssn'] = 'invalid';
$check(!$form->validate_fields(), 'Invalid CPF format');
$_POST['ssn'] = '123.456.789-01';
$target = 'https://example.invalid/next';
$mock = [200, ['type' => 'async-form-response', 'paynet-order-id' => '102', 'redirect-url' => $target]];
$result = $form->process_payment($makeOrder());
[$url, , $body] = $lastRequest();
$check($result['redirect'] === $target && strpos($url, '/sale-form/') !== false, 'Hosted payment handoff');
$check(!array_intersect_key($body, $card) && $body['ssn'] === '12345678901', 'Hosted form sends CPF without card data');
$check(!Redirect::valid('http://example.invalid/') && !Redirect::valid('https://other.invalid/')
	&& !Redirect::valid('https://user@example.invalid/'), 'Reject unauthorized destinations');
$markup = '<form method="post" action="'.$target.'"><input type="hidden" name="token" value="a&amp;b"><script>ignored</script></form>';
$check(Redirect::form($markup) === [$target, [['token', 'a&b']]] && Redirect::form($markup.$markup) === null, 'Rebuild one verification form');

$mock[1]['redirect-url'] = 'https://other.invalid/payment';
$id = $makeOrder();
$result = $form->process_payment($id);
$order = wc_get_order($id);
$check($result['result'] === 'failure' && $order->get_transaction_id() === '102'
	&& !$order->get_meta('_payneteasy_form') && wc_get_order_notes(['order_id' => $id]), 'Blocked form keeps reference and informs merchant');
$issuer = str_replace($target, 'https://issuer.invalid/verify', $markup);
$check(Redirect::form($issuer) === null, 'Unapproved issuer blocked');
$allowIssuer = static function ($hosts) {
	$hosts[] = 'issuer.invalid';
	return $hosts;
};
add_filter('payneteasy_payment_redirect_hosts', $allowIssuer);
$check(Redirect::form($issuer) === ['https://issuer.invalid/verify', [['token', 'a&b']]], 'Approved issuer handoff');
remove_filter('payneteasy_payment_redirect_hosts', $allowIssuer);
$check(!Redirect::valid('https://issuer.invalid/verify'), 'Issuer permission removed');
