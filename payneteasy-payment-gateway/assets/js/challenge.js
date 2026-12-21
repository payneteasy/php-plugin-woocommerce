(() => {
	const form = document.getElementById('payneteasy-challenge')
	if (form) {
		HTMLFormElement.prototype.submit.call(form)
		return
	}
	const link = document.getElementById('payneteasy-status')
	if (link?.dataset.wait === '1')
		setTimeout(() => location.replace(link.href), 4000)
})()
