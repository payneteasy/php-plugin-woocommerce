jQuery($ => {
	function anyExpanded()
		{ return 0 < $('#payneteasy-log details[open]').length }

	function updateButtonText()
		{ $('#payneteasy-log-toggle-all').text(anyExpanded() ? wp.i18n.__('Collapse all', 'payneteasy-payment-gateway') : wp.i18n.__('Expand all', 'payneteasy-payment-gateway')) }

	function applyTypeFilters() {
		const checked = $('#payneteasy-log-type-filters .payneteasy-log-type-filter:checked').map((_, that) => that.value).get()
		$('#payneteasy-log div').each((_, that) => $(that).toggle(checked.indexOf(that.dataset.level) !== -1))
	}

	function fetchLog(page, resetTypes = false) {
		const payload = {
			action: 'payneteasy_log_viewer_fetch',
			nonce: payneteasyLogViewer.nonce,
			date: $('#payneteasy-log-date-select').val(),
			per_page: $('#payneteasy-log-per-page-select').val(),
			page
		}

		if (!resetTypes)
			payload.types = $('#payneteasy-log-type-filters .payneteasy-log-type-filter:checked').map((_, that) => that.value).get().join(',')

		$.post(payneteasyLogViewer.ajaxUrl, payload)
			.done(resp => {
				$('#payneteasy-log').html(resp.html)
				$('#payneteasy-log-type-filters').html(resp.filters)
				$('#payneteasy-log-page-select-wrap').html(resp.pageSelect)
				updateButtonText()
				applyTypeFilters() })
			.fail(() => alert(wp.i18n.__('Failed to load log entries.', 'payneteasy-payment-gateway')))
	}

	$(document).on('heartbeat-send.payneteasyLog', (event, data) => {
		if ($('#payneteasy-log-date-select').val() === $('#payneteasy-log-date-select option:first').val())
			data.payneteasy_log_date = $('#payneteasy-log-date-select').val() })

	$(document).on('heartbeat-tick.payneteasyLog', (event, data) => {
		if (!data.payneteasy_log_counts)
			return

		$.each(data.payneteasy_log_counts, (type, count) => {
			const $count = $('.payneteasy-log-type-count[data-type="'+type+'"]')
			if (!$count.length)
				return

			const delta = count - parseInt($count.text(), 10)
			$('.payneteasy-log-type-delta[data-type="'+type+'"]').text(delta > 0 ? '+'+delta : '')
		}) })

	$('#payneteasy-log-date-select').on('change', () => fetchLog(1, true))
	$('#payneteasy-log-per-page-select').on('change', () => fetchLog(1))
	$(document).on('change', '#payneteasy-log-page-select', e => fetchLog(e.target.value))

	$('#payneteasy-log-toggle-all').on('click', () => {
		$('#payneteasy-log details').prop('open', !anyExpanded())
		updateButtonText() })

	$(document).on('change', '.payneteasy-log-type-filter', applyTypeFilters)

	$(document).on('click', '#payneteasy-log summary', e => {
		e.preventDefault()
		$(e.target).closest('details').prop('open', (_, state) => !state)
		updateButtonText() })

	updateButtonText()
})
