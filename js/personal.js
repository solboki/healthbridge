/* Health Bridge: personal settings page. */
document.addEventListener('DOMContentLoaded', () => {
	'use strict'

	const root = document.getElementById('healthbridge-personal')
	if (!root) {
		return
	}
	const hb = window.HealthBridge
	const text = hb.strings()

	// Outcome of the OAuth2 round trip, passed back in the address.
	const outcome = new URLSearchParams(window.location.search).get('healthbridge')
	if (outcome === 'connected') {
		hb.show(root, text.connected)
	} else if (outcome) {
		hb.show(root, text.refused)
	}

	const run = (button, promise) => {
		button.disabled = true
		promise
			.then(() => window.location.assign(window.location.pathname))
			.catch(() => {
				button.disabled = false
				hb.show(root, text.failed)
			})
	}

	root.querySelectorAll('.healthbridge-sync').forEach((button) => {
		button.addEventListener('click', () => {
			const url = button.closest('.healthbridge-provider').dataset.syncUrl
			run(button, hb.request('POST', url))
		})
	})

	root.querySelectorAll('.healthbridge-disconnect').forEach((button) => {
		button.addEventListener('click', () => {
			if (!window.confirm(text.disconnect)) {
				return
			}
			const url = button.closest('.healthbridge-provider').dataset.disconnectUrl
			run(button, hb.request('DELETE', url, { deleteData: false }))
		})
	})

	const purge = root.querySelector('.healthbridge-purge')
	if (purge) {
		purge.addEventListener('click', () => {
			if (!window.confirm(purge.dataset.confirm)) {
				return
			}
			run(purge, hb.request('DELETE', purge.dataset.url))
		})
	}
})
