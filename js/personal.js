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

	// Import of a file. It is sent in pieces, then read by the server.
	const form = root.querySelector('.healthbridge-import')
	if (form) {
		const note = form.querySelector('.healthbridge-import-state')
		const button = form.querySelector('button[type="submit"]')
		const parse = (json, fallback) => {
			try {
				return JSON.parse(json) || fallback
			} catch (error) {
				return fallback
			}
		}
		const sources = parse(form.dataset.sources, {})
		const fill = (template, values) => String(template || '').replace(/\{(\w+)\}/g, (all, key) => (key in values ? values[key] : all))
		const say = (message) => {
			note.textContent = message
			note.hidden = message === ''
		}
		const failure = (code) => text['importError' + String(code || 'error').charAt(0).toUpperCase() + String(code || 'error').slice(1)] || text.importErrorError
		let waiting = false
		let timer = null

		const render = (status) => {
			window.clearTimeout(timer)
			if (status.status === 'queued' || status.status === 'running') {
				waiting = true
				button.disabled = true
				say(text.importReading + (status.time ? ' ' + fill(text.importSince, { time: new Date(status.time * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) }) : ''))
				timer = window.setTimeout(poll, 10000)
			} else if (status.status === 'done') {
				if (waiting) {
					// Show the new measures in the table below.
					window.location.assign(window.location.pathname)
					return
				}
				button.disabled = false
				say(fill(text.importDone, {
					source: sources[status.source] || status.source,
					date: new Date((status.time || 0) * 1000).toLocaleString(),
					added: status.added || 0,
					workouts: status.workouts || 0,
				}) + (status.partial ? ' ' + text.importPartial : ''))
			} else if (status.status === 'failed') {
				waiting = false
				button.disabled = false
				say(failure(status.error))
			} else {
				button.disabled = false
			}
		}
		const poll = () => {
			hb.request('GET', form.dataset.statusUrl).then(render).catch(() => {
				timer = window.setTimeout(poll, 30000)
			})
		}

		// One piece, tried again twice if the network fails.
		const sendChunk = (upload, index, blob, attempt) => fetch(
			form.dataset.chunkUrl + '?upload=' + encodeURIComponent(upload) + '&index=' + index,
			{
				method: 'POST',
				headers: { requesttoken: document.head.dataset.requesttoken || '', 'Content-Type': 'application/octet-stream' },
				credentials: 'same-origin',
				body: blob,
			},
		).then((response) => {
			if (!response.ok) {
				const error = new Error('HTTP ' + response.status)
				error.refused = response.status >= 400 && response.status < 500
				throw error
			}
		}).catch((error) => {
			if (error.refused || attempt >= 2) {
				throw error
			}
			return new Promise((resolve) => window.setTimeout(resolve, 3000)).then(() => sendChunk(upload, index, blob, attempt + 1))
		})

		form.addEventListener('submit', (event) => {
			event.preventDefault()
			const file = form.elements.file.files[0]
			if (!file || file.size === 0) {
				say(text.importNoFile)
				return
			}
			button.disabled = true
			waiting = true
			say(fill(text.importSending, { percent: 0 }))
			hb.request('POST', form.dataset.startUrl).then((answer) => {
				const size = answer.chunkBytes
				const count = Math.ceil(file.size / size)
				let chain = Promise.resolve()
				for (let index = 0; index < count; index++) {
					chain = chain
						.then(() => sendChunk(answer.upload, index, file.slice(index * size, (index + 1) * size), 0))
						.then(() => say(fill(text.importSending, { percent: Math.round(100 * (index + 1) / count) })))
				}
				return chain.then(() => {
					say(text.importReading)
					return hb.request('POST', form.dataset.finishUrl, { upload: answer.upload, skipConnected: form.elements.skip.checked })
				})
			}).then(render).catch(() => {
				waiting = false
				button.disabled = false
				say(text.importErrorError)
			})
		})

		render(parse(form.dataset.status, { status: 'none' }))
	}

	// The Gadgetbridge file to follow in the files of the user.
	const gadgetbridge = root.querySelector('.healthbridge-gadgetbridge')
	if (gadgetbridge) {
		// What went wrong is said next to the field, not at the top of the page.
		const note = gadgetbridge.querySelector('.healthbridge-gadgetbridge-note')
		const save = (button, path) => {
			button.disabled = true
			note.hidden = true
			hb.request('PUT', gadgetbridge.dataset.saveUrl, { path })
				.then(() => window.location.assign(window.location.pathname))
				.catch((error) => {
					button.disabled = false
					note.textContent = error.message === 'HTTP 404' ? text.gadgetbridgeMissing : text.failed
					note.hidden = false
				})
		}
		// The file picker of Nextcloud, when the page has it: the place is saved as soon as it is chosen.
		const pick = gadgetbridge.querySelector('.healthbridge-gadgetbridge-pick')
		const dialogs = window.OC && window.OC.dialogs
		if (pick && dialogs && typeof dialogs.filepicker === 'function') {
			pick.hidden = false
			pick.addEventListener('click', () => {
				dialogs.filepicker(pick.dataset.title, (path) => {
					if (typeof path === 'string' && path !== '') {
						gadgetbridge.elements.path.value = path.replace(/^\/+/, '')
						save(pick, path)
					}
				}, false, undefined, true, undefined, undefined, { allowDirectoryChooser: true })
			})
		}
		gadgetbridge.addEventListener('submit', (event) => {
			event.preventDefault()
			save(gadgetbridge.querySelector('button[type="submit"]'), gadgetbridge.elements.path.value)
		})
		const check = gadgetbridge.querySelector('.healthbridge-gadgetbridge-check')
		if (check) {
			check.addEventListener('click', () => run(check, hb.request('POST', gadgetbridge.dataset.checkUrl)))
		}
		const stop = gadgetbridge.querySelector('.healthbridge-gadgetbridge-stop')
		if (stop) {
			stop.addEventListener('click', () => save(stop, ''))
		}
	}

	// Two sources drawn as one line on the charts page.
	const link = root.querySelector('.healthbridge-link')
	if (link) {
		const note = link.querySelector('.healthbridge-link-note')
		link.addEventListener('submit', (event) => {
			event.preventDefault()
			const first = link.elements.first.value
			const second = link.elements.second.value
			note.hidden = first !== second
			if (first !== second) {
				run(link.querySelector('button[type="submit"]'), hb.request('POST', link.dataset.saveUrl, { first, second }))
			}
		})
	}
	root.querySelectorAll('.healthbridge-link-delete').forEach((button) => {
		button.addEventListener('click', () => run(button, hb.request('DELETE', button.dataset.url)))
	})

	root.querySelectorAll('.healthbridge-import-delete').forEach((button) => {
		button.addEventListener('click', () => {
			if (!window.confirm(button.dataset.confirm)) {
				return
			}
			run(button, hb.request('DELETE', button.dataset.url))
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
