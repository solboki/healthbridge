/* Health Bridge: administration settings page. */
document.addEventListener('DOMContentLoaded', () => {
	'use strict'

	const root = document.getElementById('healthbridge-admin')
	if (!root) {
		return
	}
	const hb = window.HealthBridge
	const text = hb.strings()

	root.querySelectorAll('.healthbridge-provider-form').forEach((form) => {
		form.addEventListener('submit', (event) => {
			event.preventDefault()
			const secret = form.elements.clientSecret
			hb.request('PUT', form.dataset.url, {
				clientId: form.elements.clientId.value,
				clientSecret: secret.value,
			}).then(() => {
				secret.value = ''
				hb.show(root, text.done)
			}).catch(() => hb.show(root, text.failed))
		})
	})
})
