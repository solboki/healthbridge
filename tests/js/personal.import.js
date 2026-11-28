/* Runs the import part of personal.js against a stand-in for the page:
 * a file is cut in pieces, sent in order, and the outcome is shown. */
'use strict'

const assert = require('node:assert')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

const texts = {
	failed: 'failed',
	importNoFile: 'no file',
	importSending: 'sending {percent} %',
	importReading: 'reading',
	importDone: 'done {source} {date} {added} {workouts}',
	importPartial: 'partial',
	importErrorUnknown_format: 'unknown format',
	importErrorError: 'import failed',
}

function page(status, answers) {
	const calls = []
	const note = { textContent: '', hidden: true }
	const button = { disabled: false }
	const listeners = {}
	const file = { current: null }
	const form = {
		dataset: {
			startUrl: '/start', chunkUrl: '/chunk', finishUrl: '/finish', statusUrl: '/status',
			status: JSON.stringify(status), sources: JSON.stringify({ apple_health: 'Apple Santé' }),
		},
		elements: { file: { get files() { return file.current ? [file.current] : [] } }, skip: { checked: true } },
		querySelector: (selector) => (selector === '.healthbridge-import-state' ? note : button),
		addEventListener: (name, fn) => { listeners[name] = fn },
	}
	const root = {
		querySelector: (selector) => (selector === '.healthbridge-import' ? form : null),
		querySelectorAll: () => [],
	}
	const timers = []
	const reloads = []
	const window = {
		location: { search: '', pathname: '/settings', assign: (url) => reloads.push(url) },
		setTimeout: (fn, delay) => { timers.push({ fn, delay }); return timers.length },
		clearTimeout: () => {},
		confirm: () => true,
		HealthBridge: {
			strings: () => texts,
			show: () => {},
			request: (method, url, body) => {
				calls.push({ method, url, body })
				const answer = answers[url]
				return typeof answer === 'function' ? answer() : Promise.resolve(answer)
			},
		},
	}
	const context = {
		window,
		document: {
			head: { dataset: { requesttoken: 'token' } },
			getElementById: () => root,
			addEventListener: (name, fn) => fn(),
		},
		fetch: (url, options) => {
			calls.push({ method: options.method, url, size: options.body.size, token: options.headers.requesttoken })
			const answer = answers.chunk ? answers.chunk(calls) : { ok: true, status: 200 }
			return answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer)
		},
		URLSearchParams, Promise, JSON, Math, String, Error, Date, encodeURIComponent,
	}
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../js/personal.js'), 'utf8'), context)
	return {
		calls, note, button, timers, reloads,
		submit: (blob) => { file.current = blob; listeners.submit({ preventDefault() {} }) },
	}
}

const settle = async () => { for (let i = 0; i < 60; i++) { await new Promise((resolve) => setImmediate(resolve)) } }

async function main() {
	// The outcome of the last import is shown when the page opens.
	let p = page({ status: 'done', source: 'apple_health', added: 12, workouts: 3, partial: true, time: 1795600000 }, {})
	assert.match(p.note.textContent, /^done Apple Santé .+ 12 3 partial$/)
	assert.strictEqual(p.note.hidden, false)
	p = page({ status: 'failed', error: 'unknown_format' }, {})
	assert.strictEqual(p.note.textContent, 'unknown format')
	p = page({ status: 'failed', error: 'something_new' }, {})
	assert.strictEqual(p.note.textContent, 'import failed')
	p = page({ status: 'none' }, {})
	assert.strictEqual(p.note.hidden, true)

	// No file chosen: nothing is sent.
	p.submit(null)
	assert.strictEqual(p.note.textContent, 'no file')
	assert.strictEqual(p.calls.length, 0)

	// A file of 10 bytes in pieces of 4: three pieces, in order, then the end.
	p = page({ status: 'none' }, {
		'/start': { upload: 'abc', chunkBytes: 4 },
		'/finish': { status: 'queued' },
		'/status': { status: 'done', source: 'apple_health', added: 5, workouts: 0, time: 1 },
	})
	p.submit(new Blob(['0123456789']))
	assert.strictEqual(p.button.disabled, true)
	await settle()
	assert.deepStrictEqual(p.calls.map((call) => call.url), ['/start', '/chunk?upload=abc&index=0', '/chunk?upload=abc&index=1', '/chunk?upload=abc&index=2', '/finish'])
	assert.deepStrictEqual(p.calls.slice(1, 4).map((call) => call.size), [4, 4, 2])
	assert.strictEqual(p.calls[1].token, 'token')
	assert.deepStrictEqual(JSON.parse(JSON.stringify(p.calls[4].body)), { upload: 'abc', skipConnected: true })
	assert.strictEqual(p.note.textContent, 'reading')
	// The page asks again later, then reloads to show the new measures.
	assert.strictEqual(p.timers.length, 1)
	p.timers[0].fn()
	await settle()
	assert.deepStrictEqual(p.reloads, ['/settings'])

	// A piece that fails for the network is sent again; a refused one stops everything.
	let failures = 0
	p = page({ status: 'none' }, {
		'/start': { upload: 'abc', chunkBytes: 100 },
		'/finish': { status: 'done', source: 'renpho', added: 2, workouts: 0, time: 1 },
		chunk: () => (failures++ === 0 ? new Error('network') : { ok: true, status: 200 }),
	})
	p.submit(new Blob(['0123456789']))
	await settle()
	assert.strictEqual(p.timers.length, 1, 'waits before trying again')
	p.timers[0].fn()
	await settle()
	assert.deepStrictEqual(p.calls.map((call) => call.url), ['/start', '/chunk?upload=abc&index=0', '/chunk?upload=abc&index=0', '/finish'])
	assert.deepStrictEqual(p.reloads, ['/settings'])

	p = page({ status: 'none' }, {
		'/start': { upload: 'abc', chunkBytes: 100 },
		chunk: () => ({ ok: false, status: 400 }),
	})
	p.submit(new Blob(['0123456789']))
	await settle()
	assert.strictEqual(p.note.textContent, 'import failed')
	assert.strictEqual(p.button.disabled, false)
	assert.strictEqual(p.calls.length, 2)

	// A file read at once and refused by the server.
	p = page({ status: 'none' }, {
		'/start': { upload: 'abc', chunkBytes: 100 },
		'/finish': { status: 'failed', error: 'unknown_format' },
	})
	p.submit(new Blob(['0123456789']))
	await settle()
	assert.strictEqual(p.note.textContent, 'unknown format')
	assert.strictEqual(p.button.disabled, false)
	assert.deepStrictEqual(p.reloads, [])

	console.log('personal.import.js: ok')
}

main().catch((error) => { console.error(error); process.exit(1) })
