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

	// Sign-in with e-mail and password, then a verification code if asked.
	root.querySelectorAll('.healthbridge-signin').forEach((form) => {
		const steps = {
			login: form.querySelector('[data-step="login"]'),
			code: form.querySelector('[data-step="code"]'),
		}
		let step = 'login'
		const say = (key) => hb.show(root, text['signin' + key.charAt(0).toUpperCase() + key.slice(1)] || text.signinError)
		const goTo = (name) => {
			step = name
			steps.login.hidden = name !== 'login'
			steps.code.hidden = name !== 'code'
			if (name === 'code') {
				form.elements.code.value = ''
				form.elements.code.focus()
			}
		}

		form.addEventListener('submit', (event) => {
			event.preventDefault()
			const buttons = form.querySelectorAll('button')
			const body = step === 'login'
				? { email: form.elements.email.value, password: form.elements.password.value }
				: { code: form.elements.code.value }
			const url = step === 'login' ? form.dataset.loginUrl : form.dataset.codeUrl
			if (Object.values(body).some((value) => value.trim() === '')) {
				say('refused')
				return
			}
			buttons.forEach((button) => { button.disabled = true })
			say('wait')
			// The password leaves the page as soon as it is sent.
			form.elements.password.value = ''

			hb.request('POST', url, body).then((answer) => {
				if (answer.status === 'connected') {
					window.location.assign(window.location.pathname + '?healthbridge=connected')
					return
				}
				buttons.forEach((button) => { button.disabled = false })
				if (answer.status === 'needs_code') {
					goTo('code')
				} else if (step === 'code') {
					// A pending sign-in can only be answered once.
					goTo('login')
				}
				say(answer.status)
			}).catch(() => {
				buttons.forEach((button) => { button.disabled = false })
				goTo('login')
				say('error')
			})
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
