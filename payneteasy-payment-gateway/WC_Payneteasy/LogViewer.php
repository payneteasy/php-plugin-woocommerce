<?php
/**
 *  @author    Payneteasy
 *  @copyright 2007-2026 Payneteasy
 *  @license   MIT
 */

declare(strict_types=1);

namespace WC_Payneteasy;

if (!defined('ABSPATH')) exit;

add_filter('heartbeat_received', ['WC_Payneteasy\LogViewer', 'hook_heartbeat_received'], 10, 2);
add_filter('woocommerce_admin_status_tabs', ['WC_Payneteasy\LogViewer', 'hook_status_tabs']);
add_action('woocommerce_admin_status_content_pne-log', ['WC_Payneteasy\LogViewer', 'show']);
add_action('wp_ajax_pne_log_viewer_fetch', ['WC_Payneteasy\LogViewer', 'ajax_fetch']);
add_action('admin_enqueue_scripts', ['WC_Payneteasy\LogViewer', 'hook_enqueue_admin_scripts']);

use \Automattic\WooCommerce\Utilities\OrderUtil;
class LogViewer {

	private const TAB = 'pne-log';
	private const ENTRY_START = '/^(\S+) (\w+) (.*)$/';
	private const PER_PAGE_OPTIONS = [ 10, 25, 50, 100 ];
	private const OPTION_PER_PAGE = 'pne_log_viewer_per_page';

	public static function hook_heartbeat_received(array $response, array $data): array {
		if (!isset($data['pne_log_date']) || !current_user_can('manage_woocommerce'))
			return $response;

		if (in_array($data['pne_log_date'], self::get_dates(), true))
			$response['pne_log_counts'] = self::get_counts($data['pne_log_date']);

		return $response;
	}

	public static function hook_status_tabs(array $tabs): array
		{ return $tabs + [ self::TAB => __('Payneteasy Log', 'payneteasy-payment-gateway') ]; }

	public static function hook_enqueue_admin_scripts(string $hook): void {
		if ('woocommerce_page_wc-status' !== $hook || !isset($_GET['tab']) || !is_string($_GET['tab'])
				|| sanitize_key(wp_unslash($_GET['tab'])) !== self::TAB || !current_user_can('manage_woocommerce'))
			return;

		wp_enqueue_script('payneteasy-log-viewer', PAYNETEASY_PLUGIN_URL.'assets/js/LogViewer.js', ['jquery', 'heartbeat', 'wp-i18n'], PAYNETEASY_PLUGIN_VERSION, true);
		wp_set_script_translations('payneteasy-log-viewer', 'payneteasy-payment-gateway');
		wp_localize_script('payneteasy-log-viewer', 'pneLogViewer', [ 'ajaxUrl' => admin_url('admin-ajax.php?payneteasy_logviewer_poll'), 'nonce' => wp_create_nonce('pne_log_viewer') ]);
		wp_enqueue_style('payneteasy-log-viewer', PAYNETEASY_PLUGIN_URL.'assets/css/LogViewer.css', [], PAYNETEASY_PLUGIN_VERSION);
	}

	public static function show(): void {
		if (!current_user_can('manage_woocommerce'))
			return;
		$dates = self::get_dates();

		if (!$dates) {
			echo '<p>'.esc_html__('No log files found. Check WooCommerce → Status → Logs if logs are stored in the database.', 'payneteasy-payment-gateway').'</p>';
			return;
		}

		$date = isset($_GET['pne_log_date']) && is_string($_GET['pne_log_date']) ? sanitize_text_field(wp_unslash($_GET['pne_log_date'])) : '';
		if (!in_array($date, $dates, true))
			$date = $dates[0];
		$per_page = isset($_GET['pne_log_per_page']) ? absint(wp_unslash($_GET['pne_log_per_page'])) : 0;
		if (!in_array($per_page, self::PER_PAGE_OPTIONS, true))
			$per_page = self::default_per_page();
		$page = isset($_GET['pne_log_page']) ? max(1, absint(wp_unslash($_GET['pne_log_page']))) : 1;

		[ $html, $types, $total ] = self::build_entries($date, $page, $per_page);

		?>
		<select id="pne-log-date-select">
			<?php foreach ($dates as $d) : ?>
				<option value="<?php echo esc_attr($d); ?>" <?php selected($d, $date); ?>><?php echo esc_html($d); ?></option>
			<?php endforeach; ?>
		</select>
		<button type="button" class="button" id="pne-log-toggle-all"><?php esc_html_e('Expand all', 'payneteasy-payment-gateway'); ?></button>
		<span id="pne-log-type-filters"><?php echo wp_kses(self::render_type_filters($types), self::allowed_html()); ?></span>
		<span id="pne-log-page-select-wrap"><?php echo wp_kses(self::render_page_select($page, $per_page, $total), self::allowed_html()); ?></span>
		<?php echo wp_kses(self::render_per_page_select($per_page), self::allowed_html()); ?>
		<br><br>
		<div id="pne-log"><?php echo wp_kses($html, self::allowed_html()); ?></div>
		<?php
	}

	private static function allowed_html(): array {
		return [
			'p' => [], 'em' => [], 'details' => [], 'summary' => [], 'time' => [], 'table' => [],
			'tr' => [], 'th' => [], 'td' => [], 'code' => ['class' => true],
			'div' => ['data-level' => true], 'a' => ['href' => true],
			'label' => ['class' => true], 'span' => ['class' => true, 'data-type' => true],
			'input' => ['type' => true, 'class' => true, 'value' => true, 'checked' => true],
			'select' => ['id' => true], 'option' => ['value' => true, 'selected' => true],
		];
	}

	public static function ajax_fetch(): void {
		check_ajax_referer('pne_log_viewer', 'nonce');

		if (!current_user_can('manage_woocommerce'))
			wp_die('', '', 403);

		$date = isset($_POST['date']) && is_string($_POST['date']) ? sanitize_text_field(wp_unslash($_POST['date'])) : '';
		if (!in_array($date, self::get_dates(), true))
			wp_die('', '', 400);
		$per_page = isset($_POST['per_page']) ? absint(wp_unslash($_POST['per_page'])) : 0;
		if (!in_array($per_page, self::PER_PAGE_OPTIONS, true))
			$per_page = self::default_per_page();
		$page = isset($_POST['page']) ? max(1, absint(wp_unslash($_POST['page']))) : 1;
		$checked = isset($_POST['types']) && is_string($_POST['types'])
			? array_intersect(['EMERGENCY','ALERT','CRITICAL','ERROR','WARNING','NOTICE','INFO','DEBUG'], explode(',', sanitize_text_field(wp_unslash($_POST['types']))))
			: null;

		update_option(self::OPTION_PER_PAGE, $per_page);

		[ $html, $types, $total ] = self::build_entries($date, $page, $per_page);

		wp_send_json([
			'html' => wp_kses($html, self::allowed_html()),
			'filters' => wp_kses(self::render_type_filters($types, $checked), self::allowed_html()),
			'pageSelect' => wp_kses(self::render_page_select($page, $per_page, $total), self::allowed_html()) ]);
	}

	private static function log_file_pattern(string $date = '(\d{4}-\d{2}-\d{2})'): string
		{ return '/^'.preg_quote(PAYNETEASY_PLUGIN_ID, '/').'-'.$date.'-[0-9a-f]+\.log$/'; }

	private static function get_dates(): array {
		$dates = [];

		if (!defined('WC_LOG_DIR') || !is_dir(WC_LOG_DIR) || !is_readable(WC_LOG_DIR))
			return [];
		foreach (scandir(WC_LOG_DIR) ?: [] as $f)
			if (preg_match(self::log_file_pattern(), $f, $m))
				$dates[] = $m[1];

		rsort($dates);

		return $dates;
	}

	private static function default_per_page(): int {
		$saved = (int)get_option(self::OPTION_PER_PAGE, 0);

		return in_array($saved, self::PER_PAGE_OPTIONS, true)
			? $saved
			: self::PER_PAGE_OPTIONS[0];
	}

	private static function read_entries(string $date): array {
		foreach (scandir(WC_LOG_DIR) ?: [] as $f)
			if (preg_match(self::log_file_pattern(preg_quote($date, '/')), $f))
				return array_reverse(self::parse_entries(self::read_tail(WC_LOG_DIR.$f)));

		return [];
	}

	// The last part of a large day file: the viewer does not read many megabytes on every request
	private static bool $tail_cut = false;

	private static function read_tail(string $path, int $max = 2 * 1024 * 1024): string {
		self::$tail_cut = false;

		// Read only the bounded tail, even for a very large local WooCommerce log.
		if (!is_readable($path) || is_link($path))
			return '';
		$size = wp_filesize($path);
		self::$tail_cut = $size > $max;
		$text = file_get_contents($path, false, null, max(0, $size - $max), $max);
		if ($text === false)
			return '';
		if (self::$tail_cut) {
			$line = strpos($text, "\n");
			return $line === false ? '' : substr($text, $line + 1);
		}
		return $text;
	}

	private static function count_by_type(array $entries): array {
		$counts = [];
		foreach ($entries as $entry) {
			$level = strtoupper($entry['level']);
			$counts[$level] = ($counts[$level] ?? 0) + 1;
		}

		ksort($counts);
		return $counts;
	}

	private static function get_counts(string $date): array
		{ return self::count_by_type(self::read_entries($date)); }

	private static function build_entries(string $date, int $page, int $per_page): array {
		$entries = self::read_entries($date);
		$page = min($page, max(1, (int)ceil(count($entries) / $per_page)));

		$html = '';
		foreach (array_slice($entries, ($page - 1) * $per_page, $per_page) as $entry)
			$html .= self::render_entry($entry);

		// A large day file is shown from its end: the viewer says so (the counts are for the shown part)
		if (self::$tail_cut && 1 === $page)
			$html = '<p><em>'.esc_html(__('Only the last 2 MB of the day file are shown; the counts are for this part.', 'payneteasy-payment-gateway')).'</em></p>'.$html;

		return [ $html ?: '<p>'.__('No log entries yet.', 'payneteasy-payment-gateway').'</p>', self::count_by_type($entries), count($entries) ];
	}

	private static function render_per_page_select(int $per_page): string {
		return '<select id="pne-log-per-page-select">'
			.implode('', array_map(fn($n) => '<option value="'.$n.'"'.($n == $per_page ? ' selected' : '').'>'.$n.'</option>', self::PER_PAGE_OPTIONS))
			.'</select>';
	}

	private static function render_page_select(int $page, int $per_page, int $total): string {
		$total_pages = max(1, (int)ceil($total / $per_page));
		$page = min(max($page, 1), $total_pages);

		return '<select id="pne-log-page-select">'
			.implode('', array_map(fn($p) => '<option value="'.$p.'"'.($p == $page ? ' selected' : '').'>'.$p.'</option>', range(1, $total_pages)))
			.'</select>';
	}

	private static function render_type_filters(array $counts, ?array $checked = null): string {
		ob_start();

		foreach ($counts as $type => $count):
			$is_checked = null === $checked || in_array($type, $checked, true);
			?><label class="pne-log-type-filter-label<?php echo 'ERROR' == $type ? ' pne-log-is-error' : '' ?>">
					<input type="checkbox" class="pne-log-type-filter" value="<?php echo esc_attr($type) ?>"<?php echo $is_checked ? ' checked' : '' ?>>
						<?php echo esc_html($type) ?>
						<span class="pne-log-type-count-wrap">
							<span class="pne-log-type-count" data-type="<?php echo esc_attr($type) ?>"><?php echo (int)$count ?></span>
							<span class="pne-log-type-delta" data-type="<?php echo esc_attr($type) ?>"></span>
						</span>
				</label><?php
		endforeach;

		return ob_get_clean();
	}

	private static function parse_entries(string $content): array {
		foreach (explode("\n", $content) as $line)
			if (preg_match(self::ENTRY_START, $line, $m))
				$entries[] = [ 'time' => $m[1], 'level' => $m[2], 'text' => $m[3] ];
			elseif (isset($entries) && $line !== '')
				$entries[count($entries)-1]['text'] .= "\n$line";

		return $entries ?? [];
	}

	private static function render_entry(array $entry): string {
		$time = substr($entry['time'], 11, 8);

		// A line that starts with [ but is not a JSON list is shown as text
		if ('[' == substr($entry['text'], 0, 1) && is_array($json = json_decode($entry['text'], true)) && $json)
			return self::render_struct($entry['level'], $time, $json);
		else
			return self::render_plain($entry['level'], $time, $entry['text']);
	}

	private static function render_struct(string $level, string $time, array $json): string {
		$link = ($oid = array_column($json, 'client_orderid')[0] ?? null)
			? ' '.self::link([ null, 'client_orderid=', $oid ])
			: '';

		$html = "<div data-level='".esc_attr($level)."'><details><summary><time>".esc_html($time)."</time>".esc_html((string)array_shift($json))."$link</summary>";

		foreach (array_filter($json, 'is_array') as $hash)
			$html .= '<table>'
				.implode('', array_map(fn($k) => '<tr><th>'.esc_html($k).'</th><td>'.esc_html(is_scalar($hash[$k]) ? (string)$hash[$k] : '').'</td></tr>', array_keys($hash)))
				.'</table>';

		return $html.'</details></div>';
	}

	private static function render_plain(string $level, string $time, string $text): string {
		$no_link = preg_match('/\\bOrder #\\d+ not found\\b/', $text = esc_html($text));

		return "<div data-level='".esc_attr($level)."'><time>".esc_html($time)."</time>"
			.preg_replace_callback('!^(..)(\\w+)/(.)(\\w+) !',
					fn($m) => "<code class='{$m[1]}{$m[3]}'>{$m[1]}{$m[2]}/{$m[3]}{$m[4]}</code> ",
				$no_link ? $text : preg_replace_callback('!\\b(client_orderid=)(\d+)\\b!', fn($m) => self::link($m), $text))
			.'</div>';
	}

	private static function link(array $m): string
		{ return "<a href='".esc_url(OrderUtil::get_order_admin_edit_url((int)$m[2]))."'>".esc_html((string)$m[1]).(int)$m[2]."</a>"; }
}
