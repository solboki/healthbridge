// Run with: node tests/js/charts.smoke.js
// Runs the charts page against a small stand-in for the browser, to catch
// errors that only show when the script really runs. It checks what is built,
// not how it looks.
'use strict'
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

class Node {
	constructor(name) {
		this.name = name
		this.children = []
		this.attributes = {}
		this.dataset = {}
		this.style = {}
		this.listeners = {}
		this.hidden = false
		this.open = false
		this.clientWidth = 420
		this.text = ''
		const node = this
		this.classList = {
			add: (c) => { if (!node.classes().includes(c)) { node.className = (node.className + ' ' + c).trim() } },
			remove: (c) => { node.className = node.classes().filter((x) => x !== c).join(' ') },
			toggle: (c, on) => (on ? node.classList.add(c) : node.classList.remove(c)),
			contains: (c) => node.classes().includes(c),
		}
	}
	get className() { return this.attributes.class || '' }
	set className(value) { this.attributes.class = value }
	classes() { return this.className.split(/\s+/).filter(Boolean) }
	get textContent() { return this.text + this.children.map((child) => child.textContent).join(' ') }
	set textContent(value) { this.children = []; this.text = String(value) }
	appendChild(child) { this.children.push(child); return child }
	setAttribute(key, value) {
		this.attributes[key] = String(value)
		if (key.startsWith('data-')) {
			this.dataset[key.slice(5).replace(/-(\w)/g, (m, c) => c.toUpperCase())] = String(value)
		}
	}
	getAttribute(key) { return key in this.attributes ? this.attributes[key] : null }
	addEventListener(type, listener) { (this.listeners[type] = this.listeners[type] || []).push(listener) }
	fire(type, event) { (this.listeners[type] || []).forEach((listener) => listener(Object.assign({ preventDefault() {} }, event))) }
	getBoundingClientRect() { return { left: 0, top: 0 } }
	all() { return this.children.flatMap((child) => [child, ...child.all()]) }
	matches(selector) { return selector.startsWith('.') ? this.classes().includes(selector.slice(1)) : this.name === selector }
	querySelectorAll(selector) { return this.all().filter((node) => node.matches(selector)) }
	querySelector(selector) { return this.querySelectorAll(selector)[0] || null }
}

function page(response, saved, importing) {
	const root = new Node('div')
	root.dataset.seriesUrl = '/apps/healthbridge/series'
	const parts = {}
	if (importing) {
		root.dataset.importStatusUrl = '/apps/healthbridge/import/status'
	}
	for (const name of ['hb-sections', 'hb-message', 'hb-empty', 'hb-import', 'hb-sources']) {
		parts[name] = root.appendChild(new Node('div'))
		parts[name].className = name
		parts[name].hidden = name !== 'hb-sections'
	}
	const workouts = root.appendChild(new Node('section'))
	workouts.className = 'hb-workouts'
	workouts.hidden = true
	workouts.appendChild(new Node('tbody'))
	parts['hb-workouts'] = workouts
	const buttons = [30, 90, 365, 0].map((days) => {
		const button = root.appendChild(new Node('button'))
		button.className = 'hb-period'
		button.dataset.days = String(days)
		return button
	})
	const levels = [0, 1, 2, 3].map((level) => {
		const button = root.appendChild(new Node('button'))
		button.className = 'hb-trend'
		button.dataset.level = String(level)
		return button
	})
	const strings = new Node('template')
	strings.dataset = {
		failed: 'FAILED', latest: 'Latest value, {date}', table: 'Show as a table', date: 'Date',
		hoursMinutes: '{h} h {m} min', minutes: '{m} min', hours: '{h} h', weekOf: 'Week of {date}',
		totalDay: 'per day', totalWeek: 'daily average, by week', totalMonth: 'daily average, by month',
		readingWeek: 'weekly average', chartOf: 'Chart: {title}.',
		kilometres: '{value} km', beats: '{value} bpm', kilocalories: '{value} kcal',
		others: 'Other measures ({count})', trendOver: 'trend, average over {days} days', trendLatest: 'Trend on {date}', trendStrong: 'underlying trend',
		trendChange: '{change} since {date}', trendStable: 'Stable since {date}',
		importReading: 'READING {time}', importDone: 'DONE {date} {added}', importFailed: 'FAILED {date}',
	}
	const ready = []
	const windowListeners = {}
	const requests = []
	const timers = []
	const store = saved === undefined ? {} : typeof saved === 'object' ? saved : { 'healthbridge.period': saved }
	const window = {
		localStorage: { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = v } },
		addEventListener: (type, listener) => { windowListeners[type] = listener },
		// The note about an import waits between two checks: the test decides when.
		setTimeout: (callback, delay) => { if (delay >= 15000) { timers.push(callback) } else { callback() } return 1 },
		clearTimeout() {},
		HealthBridge: { request: (method, url) => { requests.push(url); return response(url) } },
	}
	const document = {
		documentElement: { dataset: { locale: 'fr_FR' }, lang: 'fr' },
		addEventListener: (type, listener) => ready.push(listener),
		getElementById: (id) => (id === 'healthbridge-charts' ? root : id === 'healthbridge-chart-strings' ? strings : null),
		createElement: (name) => new Node(name),
		createElementNS: (ns, name) => new Node(name),
	}
	const context = { window, document, navigator: { language: 'fr' }, Intl, console, globalThis: window }
	for (const file of ['chartmath.js', 'charts.js']) {
		vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../js', file), 'utf8'), context, { filename: file })
	}
	ready.forEach((listener) => listener())
	return { root, parts, buttons, levels, requests, store, timers, resize: () => windowListeners.resize() }
}

const settle = () => new Promise((resolve) => setImmediate(resolve))
const DAY = 86400
const to = Date.UTC(2026, 10, 27, 17) / 1000
const from = to - 90 * DAY
const serie = (provider, name, values, start, step) => {
	const points = values.map((value, i) => [start + i * step, value])
	return { name, provider, points, latest: points[points.length - 1] }
}
const data = {
	from, to, days: 90, timezone: 'Europe/Paris',
	sources: [{ id: 'garmin', name: 'Garmin' }, { id: 'withings', name: 'Withings' }],
	workouts: [
		{ time: to - 3600, sport: 'Trail', name: '<b>Tour</b> du lac', source: 'Garmin', provider: 'garmin', duration: 2710.4, distance: 8012, calories: 540, heartRate: 148 },
		{ time: to - DAY, sport: 'Yoga', name: '', source: 'Garmin', provider: 'garmin', duration: 1800, distance: null, calories: null, heartRate: null },
	],
	sections: [
		{ id: 'body', title: 'Corps', charts: [
			{ id: 'weight', title: 'Poids', unit: 'kg', main: true, duration: false, total: false, bucket: null,
				series: [serie('withings', 'Withings', [72.4, 72.1, 71.8, 71.9], from + DAY, 20 * DAY)] },
		] },
		{ id: 'heart', title: 'Cœur', charts: [
			{ id: 'bp_systolic', title: 'Tension', unit: 'mmHg', main: true, duration: false, total: false, bucket: null,
				series: [serie('withings', 'Systolique', [128, 124], from + DAY, 30 * DAY), serie('withings', 'Diastolique', [82, 79], from + DAY, 30 * DAY)] },
			{ id: 'resting_heart_rate', title: 'Repos', unit: 'bpm', main: true, duration: false, total: false, bucket: null,
				series: [serie('withings', 'Withings', [58], to - DAY, DAY), serie('garmin', 'Garmin', [55, 56, 54], to - 3 * DAY, DAY)] },
		] },
		{ id: 'activity', title: 'Activité', charts: [
			{ id: 'steps', title: 'Pas', unit: 'pas', main: true, duration: false, total: true, bucket: 'week',
				series: [serie('garmin', 'Garmin', [0, 8200, 11350, 6400], from + 4 * DAY, 7 * DAY)] },
		] },
		{ id: 'sleep', title: 'Sommeil', charts: [
			{ id: 'sleep_duration', title: 'Sommeil', unit: 's', main: true, duration: true, total: true, bucket: 'week',
				series: [serie('withings', 'Withings', [25320, 27000, 1500], from + 4 * DAY, 7 * DAY)] },
		] },
	],
}

;(async () => {
	// Normal page.
	let p = page(() => Promise.resolve(data))
	await settle()
	assert.deepEqual(p.requests, ['/apps/healthbridge/series?days=90'])
	assert.equal(p.parts['hb-message'].hidden, true, 'no error message')
	assert.equal(p.parts['hb-empty'].hidden, true)
	assert.equal(p.buttons[1].getAttribute('aria-pressed'), 'true')
	assert.equal(p.buttons[0].getAttribute('aria-pressed'), 'false')
	assert.equal(p.parts['hb-sections'].classList.contains('hb-loading'), false)
	const cards = p.root.querySelectorAll('.hb-card')
	assert.equal(cards.length, 5)
	cards.forEach((card) => {
		const svg = card.querySelector('svg')
		assert.ok(svg, 'a drawing in each card')
		for (const node of [svg, ...svg.all()]) {
			for (const [key, value] of Object.entries(node.attributes)) {
				assert.ok(!/NaN|undefined|Infinity/.test(value), node.name + ' ' + key + '=' + value)
			}
			assert.ok(!/NaN|undefined|Invalid/.test(node.text), node.name + ': ' + node.text)
		}
		assert.ok(!/NaN|undefined|Invalid|\{\w+\}/.test(card.textContent), card.textContent)
	})
	const [weight, pressure, resting, steps, sleep] = cards
	// The axis of dates names its two ends, and round dates between them that touch nothing.
	cards.forEach((card) => {
		const dates = card.querySelectorAll('.hb-tick').filter((n) => n.getAttribute('text-anchor') !== 'end' || n.getAttribute('dominant-baseline') === null)
			.filter((n) => n.getAttribute('dominant-baseline') === null)
		assert.equal(dates[0].getAttribute('text-anchor'), 'start')
		assert.equal(dates[0].text, 'août 26', 'a month and its year, no day, from 90 days on')
		assert.equal(dates[1].getAttribute('text-anchor'), 'end')
		assert.equal(dates[1].text, 'nov. 26')
		const between = dates.slice(2)
		assert.deepEqual(between.map((n) => n.text), ['oct. 26'], 'the months between: September would touch the first date, November is already named')
		const boxes = [[48, 48 + 44], ...between.map((n) => [Number(n.getAttribute('x')) - n.text.length * 3.1, Number(n.getAttribute('x')) + n.text.length * 3.1]), [404 - 50, 404]]
		boxes.forEach((box, i) => assert.ok(i === 0 || boxes[i - 1][1] < box[0], 'labels do not overlap: ' + JSON.stringify(boxes)))
		assert.equal(card.querySelectorAll('.hb-tickmark').length, 5, 'a mark under each date, named or not')
	})
	// Weight: one line, one dot, no legend, value with a French comma.
	assert.equal(weight.querySelectorAll('.hb-line').length, 1)
	assert.equal(weight.querySelectorAll('.hb-legend').length, 0)
	assert.match(weight.querySelector('.hb-stat-value').textContent, /^71,9$/)
	assert.ok(weight.querySelector('.hb-line').classList.contains('hb-stroke-1'))
	// Blood pressure: two values from one source, told apart by colour.
	assert.match(pressure.querySelector('.hb-stat-value').textContent, /^124 \/ 79$/)
	assert.deepEqual(pressure.querySelectorAll('.hb-line').map((n) => n.classes()[1]), ['hb-stroke-1', 'hb-stroke-2'])
	assert.equal(pressure.querySelector('.hb-legend').children.length, 2)
	// Two sources: Withings blue, Garmin orange; a single point is a dot only.
	assert.deepEqual(resting.querySelectorAll('.hb-dot').map((n) => n.classes()[1]), ['hb-fill-1', 'hb-fill-2'])
	assert.equal(resting.querySelectorAll('.hb-line').length, 1)
	// Columns: none for a zero; Garmin keeps its colour.
	assert.equal(steps.querySelectorAll('.hb-bar').length, 3)
	assert.ok(steps.querySelector('.hb-bar').classList.contains('hb-fill-2'))
	assert.match(steps.querySelector('.hb-card-sub').textContent, /pas · daily average, by week/)
	// Durations read as hours and minutes.
	assert.match(sleep.querySelector('.hb-stat-value').textContent, /^25 min$/)
	assert.ok(sleep.querySelectorAll('.hb-tick').some((n) => /^\d+ h$/.test(n.text)), 'hour labels')

	// Workouts: one row each; a missing figure leaves an empty cell.
	assert.equal(p.parts['hb-workouts'].hidden, false)
	const sessions = p.parts['hb-workouts'].querySelector('tbody').children
	assert.equal(sessions.length, 2)
	assert.deepEqual(sessions[0].children.slice(1).map((cell) => cell.text.replace(/\s/g, ' ')), ['Trail', '<b>Tour</b> du lac', '45 min', '8,01 km', '148 bpm', '540 kcal'])
	assert.deepEqual(sessions[1].children.slice(1).map((cell) => cell.text), ['Yoga', '', '30 min', '', '', ''])
	assert.ok(!/NaN|undefined|Invalid|\{\w+\}/.test(sessions[0].textContent + sessions[1].textContent))

	// Hover, keyboard, leave.
	for (const card of cards) {
		const svg = card.querySelector('svg')
		const tip = card.querySelector('.hb-tooltip')
		assert.equal(tip.hidden, true)
		svg.fire('pointermove', { clientX: 200 })
		assert.equal(tip.hidden, false)
		assert.ok(tip.children.length >= 2, 'a date and at least one value')
		assert.ok(!/NaN|undefined|Invalid|\{\w+\}/.test(tip.textContent), tip.textContent)
		svg.fire('pointerleave', {})
		assert.equal(tip.hidden, true)
		svg.fire('focus', {})
		const first = tip.textContent
		svg.fire('keydown', { key: 'ArrowLeft' })
		assert.equal(tip.hidden, false)
		if (card !== resting) {
			assert.notEqual(tip.textContent, first, 'the arrow moves to another date')
		}
		svg.fire('keydown', { key: 'ArrowRight' })
		svg.fire('keydown', { key: 'ArrowRight' })
		assert.equal(tip.textContent, first)
		svg.fire('keydown', { key: 'Escape' })
		assert.equal(tip.hidden, true)
		svg.fire('blur', {})
	}
	steps.querySelector('svg').fire('focus', {})
	assert.equal(steps.querySelectorAll('.hb-bar-active').length, 1)
	assert.match(steps.querySelector(".hb-tooltip").textContent, /Week of .*6\s400\spas/)
	assert.match(sleep.querySelector('.hb-tooltip').textContent, /^$|./)

	// Table view, built on first opening only.
	const details = pressure.querySelector('details')
	details.open = true
	details.fire('toggle', {})
	details.fire('toggle', {})
	assert.equal(details.querySelectorAll('table').length, 1)
	const rows = details.querySelector('tbody').children
	assert.equal(rows.length, 2)
	assert.match(rows[0].textContent, /124\smmHg 79\smmHg/)
	const mixed = resting.querySelector('details')
	mixed.open = true
	mixed.fire('toggle', {})
	assert.equal(mixed.querySelector('tbody').children.length, 3)

	// Resize redraws without piling up drawings.
	p.resize()
	assert.equal(weight.querySelectorAll('svg').length, 1)

	// Another period.
	p.buttons[0].fire('click', {})
	await settle()
	assert.equal(p.requests[1], '/apps/healthbridge/series?days=30')
	assert.equal(p.store['healthbridge.period'], '30')
	assert.equal(p.buttons[0].getAttribute('aria-pressed'), 'true')
	assert.equal(p.root.querySelectorAll('.hb-card').length, 5)

	// Remembered period, including "everything".
	p = page(() => Promise.resolve(data), '0')
	await settle()
	assert.deepEqual(p.requests, ['/apps/healthbridge/series?days=0'])
	p = page(() => Promise.resolve(data), 'nonsense')
	await settle()
	assert.deepEqual(p.requests, ['/apps/healthbridge/series?days=90'])

	// A section shows its main measures; the others wait folded and are drawn when shown.
	const crowded = JSON.parse(JSON.stringify(data))
	crowded.sections[0].charts.push({ id: 'fat_mass', title: 'Masse grasse', unit: 'kg', main: false, duration: false, total: false, bucket: null,
		series: [serie('withings', 'Withings', [14.2, 14.0], from + DAY, 30 * DAY)] })
	crowded.sections.push({ id: 'stress', title: 'Stress', charts: ['stress_max', 'body_battery_low'].map((id) => (
		{ id, title: id, unit: '', main: false, duration: false, total: false, bucket: null, series: [serie('garmin', 'Garmin', [40, 42, 38], from + DAY, 10 * DAY)] })) })
	p = page(() => Promise.resolve(crowded))
	await settle()
	assert.equal(p.root.querySelectorAll('.hb-card').length, 8)
	let folds = p.root.querySelectorAll('.hb-more')
	assert.equal(folds.length, 2, 'only where something is left to show')
	assert.equal(folds[0].querySelector('summary').textContent, 'Other measures (1)')
	assert.equal(folds[0].querySelectorAll('.hb-card').length, 1)
	assert.equal(folds[0].querySelectorAll('svg').length, 0, 'not drawn while folded')
	// No main measure in the section: the first one stands for it.
	const stress = p.root.querySelectorAll('.hb-section')[4]
	assert.equal(stress.querySelectorAll('.hb-card').length, 2)
	assert.equal(stress.querySelector('.hb-more').querySelectorAll('.hb-card').length, 1)
	assert.equal(stress.querySelector('.hb-grid').querySelectorAll('svg').length, 1)
	p.resize()
	assert.equal(folds[0].querySelectorAll('svg').length, 0)
	folds[0].open = true
	folds[0].fire('toggle', {})
	assert.equal(folds[0].querySelectorAll('svg').length, 1)
	assert.equal(p.store['healthbridge.sections.open'], '["body"]')
	p = page(() => Promise.resolve(crowded), p.store)
	await settle()
	folds = p.root.querySelectorAll('.hb-more')
	assert.equal(folds[0].open, true, 'what was unfolded stays so')
	assert.equal(folds[0].querySelectorAll('svg').length, 1)
	assert.equal(folds[1].open, false)
	folds[0].open = false
	folds[0].fire('toggle', {})
	assert.equal(p.store['healthbridge.sections.open'], '[]')

	// Sources: one button each, all on; switching one off needs no new request.
	p = page(() => Promise.resolve(data))
	await settle()
	const chips = p.parts['hb-sources'].children
	assert.equal(p.parts['hb-sources'].hidden, false)
	assert.deepEqual(chips.map((chip) => chip.textContent.trim()), ['Garmin', 'Withings'])
	assert.deepEqual(chips.map((chip) => chip.getAttribute('aria-pressed')), ['true', 'true'])
	assert.ok(chips[0].querySelector('.hb-key').classList.contains('hb-bg-2'), 'the colour of its lines')
	chips[0].fire('click', {})
	assert.equal(p.requests.length, 1)
	assert.equal(p.store['healthbridge.sources.hidden'], '["garmin"]')
	assert.deepEqual(p.parts['hb-sources'].children.map((chip) => chip.getAttribute('aria-pressed')), ['false', 'true'])
	assert.deepEqual(p.root.querySelectorAll('.hb-section-title').map((n) => n.text), ['Corps', 'Cœur', 'Sommeil'], 'a section left without a source goes')
	assert.equal(p.root.querySelectorAll('.hb-card').length, 4)
	assert.equal(p.root.querySelectorAll('.hb-card')[2].querySelectorAll('.hb-dot').length, 1)
	assert.equal(p.root.querySelectorAll('.hb-card')[2].querySelectorAll('.hb-legend').length, 0)
	assert.equal(p.parts['hb-workouts'].hidden, true)
	assert.equal(p.parts['hb-empty'].hidden, true)
	// The choice is remembered.
	let again = page(() => Promise.resolve(data), p.store)
	await settle()
	assert.equal(again.root.querySelectorAll('.hb-card').length, 4)
	// Switching the last one off brings every source back.
	p.parts['hb-sources'].children[1].fire('click', {})
	assert.equal(p.store['healthbridge.sources.hidden'], '[]')
	assert.equal(p.root.querySelectorAll('.hb-card').length, 5)
	assert.equal(p.parts['hb-workouts'].hidden, false)
	// A source hidden earlier that is the only one of this period is shown all the same.
	const alone = JSON.parse(JSON.stringify(data))
	alone.sources = [{ id: 'garmin', name: 'Garmin' }]
	again = page(() => Promise.resolve(alone), { 'healthbridge.sources.hidden': '["garmin"]' })
	await settle()
	assert.equal(again.parts['hb-sources'].hidden, true, 'nothing to choose with one source')
	assert.ok(again.root.querySelectorAll('.hb-card').length > 0)
	again = page(() => Promise.resolve(data), { 'healthbridge.sources.hidden': 'not json' })
	await settle()
	assert.equal(again.root.querySelectorAll('.hb-card').length, 5)

	// Trend view: asked from the server, drawn as lines, with where the line ends and how far it moved.
	const smoothed = JSON.parse(JSON.stringify(data))
	smoothed.trend = 2
	smoothed.sections.forEach((section) => section.charts.forEach((chart) => {
		chart.trend = 2
		chart.window = 14
		chart.bucket = chart.total ? 'day' : null
	}))
	smoothed.sections[0].charts[0].series[0].points[3][1] = 72.4
	const strong = JSON.parse(JSON.stringify(smoothed))
	strong.trend = 3
	strong.sections.forEach((section) => section.charts.forEach((chart) => {
		chart.trend = 3
		chart.window = null
	}))
	const byLevel = (url) => Promise.resolve(url.includes('trend=3') ? strong : url.includes('trend=') ? smoothed : data)
	p = page(byLevel)
	await settle()
	assert.deepEqual(p.levels.map((button) => button.getAttribute('aria-pressed')), ['true', 'false', 'false', 'false'])
	assert.equal(p.root.querySelectorAll('.hb-change').length, 0)
	p.levels[2].fire('click', {})
	await settle()
	assert.equal(p.requests[1], '/apps/healthbridge/series?days=90&trend=2')
	assert.deepEqual(p.levels.map((button) => button.getAttribute('aria-pressed')), ['false', 'false', 'true', 'false'])
	assert.equal(p.store['healthbridge.smoothing'], '2')
	const trendCards = p.root.querySelectorAll('.hb-card')
	assert.equal(trendCards.length, 5)
	assert.equal(trendCards[3].querySelectorAll('.hb-bar').length, 0, 'no columns in trend view')
	assert.equal(trendCards[3].querySelectorAll('.hb-line').length, 1)
	assert.match(trendCards[3].querySelector('.hb-card-sub').textContent, /pas · trend, average over 14 days/)
	assert.match(trendCards[3].querySelector('.hb-stat-date').textContent, /^Trend on \d/)
	assert.match(trendCards[3].querySelector('.hb-change').textContent, /^\+6\s400\spas since \d/)
	assert.match(trendCards[0].querySelector('.hb-change').textContent, /^Stable since \d/)
	assert.match(trendCards[4].querySelector('.hb-change').textContent, /^\u22126 h 37 min since \d/)
	assert.equal(trendCards[1].querySelectorAll('.hb-change').length, 0, 'two values: no single change to tell')
	trendCards.forEach((card) => {
		assert.ok(!/NaN|undefined|Invalid|\{\w+\}/.test(card.textContent), card.textContent)
		card.querySelector('svg').fire('focus', {})
		assert.ok(!/NaN|undefined|Invalid|\{\w+\}|\d:\d/.test(card.querySelector('.hb-tooltip').textContent), 'a day, not a time')
	})
	assert.match(trendCards[0].querySelector('.hb-line').getAttribute('d'), /^M[\d.,]+( L[\d.,]+)+$/, 'straight segments')
	// Strong: the underlying trend, drawn as a curve.
	p.levels[3].fire('click', {})
	await settle()
	assert.equal(p.requests[2], '/apps/healthbridge/series?days=90&trend=3')
	const strongCards = p.root.querySelectorAll('.hb-card')
	assert.match(strongCards[3].querySelector('.hb-card-sub').textContent, /pas · underlying trend$/)
	assert.equal(strongCards[3].querySelectorAll('.hb-bar').length, 0)
	strongCards.forEach((card) => {
		assert.ok(!/NaN|undefined|Invalid|\{\w+\}/.test(card.textContent), card.textContent)
		card.querySelectorAll('.hb-line').forEach((line) => {
			assert.match(line.getAttribute('d'), /^M[\d.,-]+( C[\d.,-]+ [\d.,-]+ [\d.,-]+)+$/, 'a curve')
		})
	})
	assert.match(strongCards[3].querySelector('.hb-change').textContent, /^\+6\s400\spas since \d/)
	// Remembered, and the period buttons keep it.
	p = page(byLevel, p.store)
	await settle()
	assert.deepEqual(p.requests, ['/apps/healthbridge/series?days=90&trend=3'])
	p.buttons[2].fire('click', {})
	await settle()
	assert.equal(p.requests[1], '/apps/healthbridge/series?days=365&trend=3')
	p.levels[0].fire('click', {})
	await settle()
	assert.equal(p.requests[2], '/apps/healthbridge/series?days=365')
	// A level that does not exist is not asked for.
	p = page(byLevel, { 'healthbridge.smoothing': '9' })
	await settle()
	assert.deepEqual(p.requests, ['/apps/healthbridge/series?days=90'])

	// No data at all.
	p = page(() => Promise.resolve({ from, to, days: 90, sections: [] }))
	await settle()
	assert.equal(p.parts['hb-empty'].hidden, false)
	assert.equal(p.parts['hb-message'].hidden, true)
	assert.equal(p.parts['hb-workouts'].hidden, true)

	// Server error.
	p = page(() => Promise.reject(new Error('HTTP 500')))
	await settle()
	assert.equal(p.parts['hb-message'].hidden, false)
	assert.equal(p.parts['hb-message'].textContent, 'FAILED')
	assert.equal(p.parts['hb-sections'].classList.contains('hb-loading'), false)

	// A file is being read: the page says so, then shows the new measures by itself.
	const now = Math.floor(Date.now() / 1000)
	let answers = [{ status: 'running', time: now - 120 }, { status: 'running', time: now - 120 }, { status: 'done', time: now, added: 51298, source: 'apple_health' }]
	const served = (url) => Promise.resolve(url.includes('import') ? answers.shift() : data)
	p = page(served, undefined, true)
	await settle()
	assert.match(p.parts['hb-import'].textContent, /^READING .*\d/)
	assert.equal(p.parts['hb-import'].hidden, false)
	assert.equal(p.timers.length, 1)
	p.timers.shift()()
	await settle()
	assert.match(p.parts['hb-import'].textContent, /^READING/)
	p.timers.shift()()
	await settle()
	assert.match(p.parts['hb-import'].textContent, /^DONE .* 51298$/)
	assert.equal(p.timers.length, 0, 'nothing left to wait for')
	assert.deepEqual(p.requests.filter((url) => url.includes('series')), ['/apps/healthbridge/series?days=90', '/apps/healthbridge/series?days=90'], 'charts read again once the import is in')

	// What ended a while ago is recalled for a day, then no longer.
	answers = [{ status: 'failed', time: now - 3600, error: 'unreadable' }]
	p = page(served, undefined, true)
	await settle()
	assert.match(p.parts['hb-import'].textContent, /^FAILED/)
	answers = [{ status: 'done', time: now - 3 * 86400, added: 12 }]
	p = page(served, undefined, true)
	await settle()
	assert.equal(p.parts['hb-import'].hidden, true)
	answers = [{ status: 'none' }]
	p = page(served, undefined, true)
	await settle()
	assert.equal(p.parts['hb-import'].hidden, true)
	assert.equal(p.requests.filter((url) => url.includes('series')).length, 1)

	// The status cannot be read: the charts are there all the same.
	p = page((url) => (url.includes('import') ? Promise.reject(new Error('HTTP 500')) : Promise.resolve(data)), undefined, true)
	await settle()
	assert.equal(p.parts['hb-import'].hidden, true)
	assert.equal(p.parts['hb-message'].hidden, true)
	assert.equal(p.root.querySelectorAll('.hb-card').length, 5)

	console.log('charts: smoke test passed')
})().catch((error) => { console.error(error); process.exit(1) })
