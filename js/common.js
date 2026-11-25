/* Health Bridge: tiny helpers shared by the settings pages. No dependency, no build step. */
(function() {
	'use strict'

	window.HealthBridge = {
		/** Call one of our own routes with the CSRF token of the session. */
		request(method, url, body) {
			const headers = { requesttoken: document.head.dataset.requesttoken || '' }
			if (body !== undefined) {
				headers['Content-Type'] = 'application/json'
			}
			return fetch(url, {
				method,
				headers,
				credentials: 'same-origin',
				body: body === undefined ? undefined : JSON.stringify(body),
			}).then((response) => {
				if (!response.ok) {
					throw new Error('HTTP ' + response.status)
				}
				return response.json()
			})
		},

		strings() {
			const node = document.getElementById('healthbridge-strings')
			return node ? node.dataset : {}
		},

		show(root, text) {
			const node = root.querySelector('.healthbridge-message')
			if (node) {
				node.textContent = text
				node.hidden = false
			}
		},
	}
})()
