/* Health Bridge: charts page. Plain DOM and SVG, no dependency, no build step. */
document.addEventListener('DOMContentLoaded', () => {
	'use strict'

	const root = document.getElementById('healthbridge-charts')
	if (!root) {
		return
	}
	const hb = window.HealthBridge
	const math = window.HealthBridgeMath
	const text = document.getElementById('healthbridge-chart-strings').dataset
	const sections = root.querySelector('.hb-sections')
	const message = root.querySelector('.hb-message')
	const empty = root.querySelector('.hb-empty')
	const workouts = root.querySelector('.hb-workouts')
	const SVG = 'http://www.w3.org/2000/svg'
	const STORAGE_KEY = 'healthbridge.period'
	const TREND_KEY = 'healthbridge.smoothing'
	const STRONG = 3
	const HIDDEN_KEY = 'healthbridge.sources.hidden'
	const OPEN_KEY = 'healthbridge.sections.open'

	// What the reader chose on this device. Private browsing: simply not remembered.
	const remembered = (key, fallback) => {
		try {
			const saved = window.localStorage.getItem(key)
			return saved === null ? fallback : saved
		} catch (error) {
			return fallback
		}
	}
	const remember = (key, value) => {
		try {
			window.localStorage.setItem(key, value)
		} catch (error) {
			// Nothing to do.
		}
	}
	const rememberedSet = (key) => {
		try {
			const list = JSON.parse(remembered(key, '[]'))
			return new Set(Array.isArray(list) ? list.map(String) : [])
		} catch (error) {
			return new Set()
		}
	}

	// Colour follows the source, never its rank: a source keeps its colour
	// whatever else is on the chart. Slots are defined in charts.css.
	const PROVIDER_SLOTS = { withings: 1, garmin: 2, apple_health: 4, renpho: 5 }
	const OTHER_SLOT = 3

	const locale = (document.documentElement.dataset.locale || document.documentElement.lang || navigator.language || 'en').replace('_', '-')
	const safeFormat = (make, fallback) => {
		try {
			return make(locale)
		} catch (error) {
			return make(fallback)
		}
	}
	const dayFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { day: 'numeric', month: 'short' }), 'en')
	const fullDayFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { day: 'numeric', month: 'long', year: 'numeric' }), 'en')
	const monthFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { month: 'short', year: '2-digit' }), 'en')
	const fullMonthFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { month: 'long', year: 'numeric' }), 'en')
	const monthOnlyFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { month: 'short' }), 'en')
	const shortDateFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { day: '2-digit', month: '2-digit', year: '2-digit' }), 'en')
	const yearFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { year: 'numeric' }), 'en')
	const timeFormat = safeFormat((l) => new Intl.DateTimeFormat(l, { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' }), 'en')
	const numberFormats = {}
	const formatNumber = (value, digits) => {
		if (!numberFormats[digits]) {
			numberFormats[digits] = safeFormat((l) => new Intl.NumberFormat(l, { maximumFractionDigits: digits }), 'en')
		}
		return numberFormats[digits].format(value)
	}

	const fill = (template, values) => template.replace(/\{(\w+)\}/g, (match, key) => (key in values ? values[key] : match))

	const el = (name, className, content) => {
		const node = document.createElement(name)
		if (className) {
			node.className = className
		}
		if (content !== undefined) {
			node.textContent = content
		}
		return node
	}
	const svg = (name, attributes) => {
		const node = document.createElementNS(SVG, name)
		Object.keys(attributes || {}).forEach((key) => node.setAttribute(key, attributes[key]))
		return node
	}

	/** A value as people read it, without its unit. */
	const formatValue = (chart, value) => {
		if (chart.duration) {
			const parts = math.hoursMinutes(value)
			const minutes = String(parts.minutes).padStart(2, '0')
			return parts.hours > 0
				? fill(text.hoursMinutes, { h: parts.hours, m: minutes })
				: fill(text.minutes, { m: parts.minutes })
		}
		const size = Math.abs(value)
		return formatNumber(value, size < 10 ? 2 : size < 1000 ? 1 : 0)
	}
	const withUnit = (chart, value) => {
		const formatted = formatValue(chart, value)
		return chart.duration || !chart.unit ? formatted : formatted + ' ' + chart.unit
	}
	const formatTick = (chart, value, step) => {
		if (chart.duration) {
			return step >= 3600 && value % 3600 === 0
				? fill(text.hours, { h: value / 3600 })
				: formatValue(chart, value)
		}
		return formatNumber(value, step < 0.1 ? 2 : step < 1 ? 1 : 0)
	}
	/** The moment a point stands for: a time, a day, a week or a month. */
	const formatMoment = (chart, time) => {
		const date = new Date(time * 1000)
		if (chart.bucket === 'month') {
			return fullMonthFormat.format(date)
		}
		if (chart.bucket === 'week') {
			return fill(text.weekOf, { date: fullDayFormat.format(new Date((time - 3 * 86400) * 1000)) })
		}
		return chart.total || chart.trend ? fullDayFormat.format(date) : timeFormat.format(date)
	}

	const slotOf = (chart, series, index) => {
		// A chart that mixes two kinds of values (blood pressure) tells them
		// apart by colour; every other chart tells the sources apart.
		if (chart.byType) {
			return index + 1
		}
		return PROVIDER_SLOTS[series.provider] || OTHER_SLOT
	}

	const subtitle = (chart) => {
		const parts = []
		if (chart.unit && !chart.duration) {
			parts.push(chart.unit)
		}
		if (chart.trend) {
			parts.push(chart.window ? fill(text.trendOver, { days: chart.window }) : text.trendStrong)
		} else if (chart.total) {
			parts.push(chart.bucket === 'month' ? text.totalMonth : chart.bucket === 'week' ? text.totalWeek : text.totalDay)
		} else if (chart.bucket === 'week') {
			parts.push(text.readingWeek)
		}
		return parts.join(' · ')
	}

	/** Draw one chart inside `plot`. Called again when the width changes. */
	const draw = (chart, plot, period) => {
		plot.textContent = ''
		const width = Math.max(280, Math.floor(plot.clientWidth))
		const height = 200
		const margin = { top: 12, right: 16, bottom: 26, left: 48 }
		const innerWidth = width - margin.left - margin.right
		const innerHeight = height - margin.top - margin.bottom

		// A trend is a line, whatever it smooths: columns would bring the steps back.
		const columns = chart.total && chart.series.length === 1 && !chart.trend
		let low = Infinity
		let high = -Infinity
		const times = new Set()
		chart.series.forEach((series) => series.points.forEach((point) => {
			low = Math.min(low, point[1])
			high = Math.max(high, point[1])
			times.add(point[0])
		}))
		const sortedTimes = Array.from(times).sort((a, b) => a - b)
		const axis = math.valueAxis(low, high, { fromZero: chart.total && !chart.trend, duration: chart.duration, count: 4 })
		const y = math.scale(axis.min, axis.max, margin.top + innerHeight, margin.top)
		const x = math.scale(period.from, period.to, margin.left, margin.left + innerWidth)

		const picture = svg('svg', {
			class: 'hb-svg', width, height, viewBox: '0 0 ' + width + ' ' + height,
			role: 'img', tabindex: '0', 'aria-label': fill(text.chartOf, { title: chart.title }),
		})

		// Grid and value labels.
		axis.ticks.forEach((tick, index) => {
			picture.appendChild(svg('line', {
				class: index === 0 ? 'hb-baseline' : 'hb-gridline',
				x1: margin.left, x2: margin.left + innerWidth, y1: y(tick), y2: y(tick),
			}))
			const label = svg('text', { class: 'hb-tick', x: margin.left - 8, y: y(tick), 'text-anchor': 'end', 'dominant-baseline': 'middle' })
			label.textContent = formatTick(chart, tick, axis.step)
			picture.appendChild(label)
		})
		// Date labels: the first and the last day of the period at both ends,
		// and between them as many round dates as there is room for.
		// More dates are marked than named: the marks keep the rhythm where a name would not fit.
		const days = (period.to - period.from) / 86400
		const bottom = margin.top + innerHeight
		const right = margin.left + innerWidth
		const widthOf = (words) => words.length * 6.2 // about, at this size of text
		const mark = (position) => picture.appendChild(svg('line', { class: 'hb-tickmark', x1: position, x2: position, y1: bottom, y2: bottom + 4 }))
		const write = (position, anchor, words) => {
			const label = svg('text', { class: 'hb-tick', x: position, y: height - 8, 'text-anchor': anchor })
			label.textContent = words
			picture.appendChild(label)
		}
		// With the year at both ends, a month between them needs no year of its own.
		const endOf = (time) => (days <= 62 ? dayFormat : shortDateFormat).format(new Date(time * 1000))
		const first = endOf(period.from)
		const last = endOf(period.to)
		mark(margin.left)
		mark(right)
		write(margin.left, 'start', first)
		write(right, 'end', last)
		const between = math.timeTicks(period.from, period.to, 12).map((tick) => {
			const date = new Date(tick.time * 1000)
			const words = tick.kind === 'year' ? yearFormat.format(date)
				: tick.kind === 'day' ? dayFormat.format(date)
					: days <= 400 ? monthOnlyFormat.format(date) : monthFormat.format(date)
			return { centre: x(tick.time), width: widthOf(words), words }
		}).filter((label) => label.centre > margin.left + 2 && label.centre < right - 2)
		between.forEach((label) => mark(label.centre))
		math.fitLabels(between, [[margin.left, margin.left + widthOf(first)], [right - widthOf(last), right]], 8)
			.forEach((index) => write(between[index].centre, 'middle', between[index].words))

		// Marks.
		const baseline = y(axis.min)
		chart.series.forEach((series, index) => {
			const slot = slotOf(chart, series, index)
			if (columns) {
				const slotWidth = innerWidth * math.bucketSeconds(chart.bucket) / Math.max(1, period.to - period.from)
				const barWidth = Math.max(1, Math.min(24, slotWidth - 2))
				series.points.forEach((point) => {
					const top = y(point[1])
					const tall = baseline - top
					if (tall <= 0) {
						return
					}
					const left = x(point[0]) - barWidth / 2
					const radius = Math.min(4, barWidth / 2, tall)
					// Rounded at the data end, square on the baseline.
					picture.appendChild(svg('path', {
						class: 'hb-bar hb-fill-' + slot, 'data-time': point[0],
						d: 'M' + left + ',' + baseline
							+ ' V' + (top + radius)
							+ ' Q' + left + ',' + top + ' ' + (left + radius) + ',' + top
							+ ' H' + (left + barWidth - radius)
							+ ' Q' + (left + barWidth) + ',' + top + ' ' + (left + barWidth) + ',' + (top + radius)
							+ ' V' + baseline + ' Z',
					}))
				})
				return
			}
			if (series.points.length > 1) {
				picture.appendChild(svg('path', {
					class: 'hb-line hb-stroke-' + slot,
					// The strong trend is a curve: no corner between two of its points.
					d: chart.trend === STRONG
						? math.smoothPath(series.points.map((point) => [x(point[0]), y(point[1])]))
						: series.points.map((point, i) => (i === 0 ? 'M' : 'L') + x(point[0]).toFixed(1) + ',' + y(point[1]).toFixed(1)).join(' '),
				}))
			}
			// The last point carries a dot, with a ring in the colour of the page.
			const last = series.points[series.points.length - 1]
			picture.appendChild(svg('circle', { class: 'hb-dot hb-fill-' + slot, cx: x(last[0]), cy: y(last[1]), r: 4 }))
		})

		// Hover layer: a line that snaps to the nearest date, and one tooltip
		// that lists every series at that date.
		const crosshair = svg('line', { class: 'hb-crosshair', y1: margin.top, y2: margin.top + innerHeight, visibility: 'hidden' })
		picture.appendChild(crosshair)
		const tooltip = el('div', 'hb-tooltip')
		tooltip.hidden = true
		let current = -1

		const show = (index) => {
			if (index < 0 || index >= sortedTimes.length) {
				return
			}
			current = index
			const time = sortedTimes[index]
			const position = x(time)
			crosshair.setAttribute('x1', position)
			crosshair.setAttribute('x2', position)
			crosshair.setAttribute('visibility', 'visible')
			picture.querySelectorAll('.hb-bar').forEach((bar) => {
				bar.classList.toggle('hb-bar-active', Number(bar.getAttribute('data-time')) === time)
			})

			tooltip.textContent = ''
			tooltip.appendChild(el('div', 'hb-tooltip-date', formatMoment(chart, time)))
			chart.series.forEach((series, i) => {
				const point = series.points.find((candidate) => candidate[0] === time)
				if (!point) {
					return
				}
				const row = el('div', 'hb-tooltip-row')
				row.appendChild(el('span', 'hb-key hb-bg-' + slotOf(chart, series, i)))
				row.appendChild(el('strong', '', withUnit(chart, point[1])))
				if (chart.series.length > 1) {
					row.appendChild(el('span', 'hb-tooltip-name', series.name))
				}
				tooltip.appendChild(row)
			})
			tooltip.hidden = false
			const onRight = position < width / 2
			tooltip.style.left = onRight ? (position + 12) + 'px' : ''
			tooltip.style.right = onRight ? '' : (width - position + 12) + 'px'
		}
		const hide = () => {
			current = -1
			crosshair.setAttribute('visibility', 'hidden')
			tooltip.hidden = true
			picture.querySelectorAll('.hb-bar-active').forEach((bar) => bar.classList.remove('hb-bar-active'))
		}

		picture.addEventListener('pointermove', (event) => {
			const box = picture.getBoundingClientRect()
			const time = period.from + ((event.clientX - box.left - margin.left) / innerWidth) * (period.to - period.from)
			show(math.nearest(sortedTimes, time))
		})
		picture.addEventListener('pointerleave', hide)
		picture.addEventListener('focus', () => show(current >= 0 ? current : sortedTimes.length - 1))
		picture.addEventListener('blur', hide)
		picture.addEventListener('keydown', (event) => {
			if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
				event.preventDefault()
				const start = current >= 0 ? current : sortedTimes.length - 1
				show(Math.max(0, Math.min(sortedTimes.length - 1, start + (event.key === 'ArrowLeft' ? -1 : 1))))
			} else if (event.key === 'Escape') {
				hide()
			}
		})

		plot.appendChild(picture)
		plot.appendChild(tooltip)
	}

	/** The same values as a table, for those who prefer reading numbers. */
	const buildTable = (chart) => {
		const table = el('table', 'hb-table')
		const head = el('tr')
		head.appendChild(el('th', '', text.date))
		chart.series.forEach((series) => head.appendChild(el('th', 'hb-number', series.name)))
		const thead = el('thead')
		thead.appendChild(head)
		table.appendChild(thead)

		const rows = new Map()
		chart.series.forEach((series, index) => series.points.forEach((point) => {
			if (!rows.has(point[0])) {
				rows.set(point[0], [])
			}
			rows.get(point[0])[index] = point[1]
		}))
		const body = el('tbody')
		Array.from(rows.keys()).sort((a, b) => b - a).forEach((time) => {
			const row = el('tr')
			row.appendChild(el('td', '', formatMoment(chart, time)))
			chart.series.forEach((series, index) => {
				const value = rows.get(time)[index]
				row.appendChild(el('td', 'hb-number', value === undefined ? '' : withUnit(chart, value)))
			})
			body.appendChild(row)
		})
		table.appendChild(body)
		return table
	}

	const redraws = []

	const buildCard = (chart, period) => {
		// Blood pressure shows two kinds of values from one source.
		chart.byType = new Set(chart.series.map((series) => series.provider)).size === 1 && chart.series.length > 1

		const card = el('section', 'hb-card')
		const head = el('div', 'hb-card-head')
		head.appendChild(el('h4', 'hb-card-title', chart.title))
		const note = subtitle(chart)
		if (note) {
			head.appendChild(el('p', 'hb-card-sub', note))
		}
		card.appendChild(head)

		// Headline: the most recent value of each series. In trend view, where
		// the smoothed line ends, and how far it moved over the period.
		const ending = (series) => (chart.trend ? series.points[series.points.length - 1] : series.latest)
		const newest = chart.series.reduce((time, series) => Math.max(time, ending(series)[0]), 0)
		const stat = el('p', 'hb-stat')
		const values = chart.series.filter((series) => chart.byType || ending(series)[0] === newest)
		stat.appendChild(el('strong', 'hb-stat-value', values.map((series) => formatValue(chart, ending(series)[1])).join(' / ')))
		if (chart.unit && !chart.duration) {
			stat.appendChild(el('span', 'hb-stat-unit', chart.unit))
		}
		stat.appendChild(el('span', 'hb-stat-date', fill(chart.trend ? text.trendLatest : text.latest, { date: fullDayFormat.format(new Date(newest * 1000)) })))
		card.appendChild(stat)
		if (chart.trend && values.length === 1 && values[0].points.length > 1) {
			const start = values[0].points[0]
			const moved = ending(values[0])[1] - start[1]
			const since = fullDayFormat.format(new Date(start[0] * 1000))
			const size = withUnit(chart, Math.abs(moved))
			card.appendChild(el('p', 'hb-change', size === withUnit(chart, 0)
				? fill(text.trendStable, { date: since })
				: fill(text.trendChange, { change: (moved > 0 ? '+' : '\u2212') + size, date: since })))
		}

		// With one series the title already says what is drawn.
		if (chart.series.length > 1) {
			const legend = el('ul', 'hb-legend')
			chart.series.forEach((series, index) => {
				const item = el('li')
				item.appendChild(el('span', 'hb-key hb-bg-' + slotOf(chart, series, index)))
				item.appendChild(el('span', '', series.name))
				legend.appendChild(item)
			})
			card.appendChild(legend)
		}

		const plot = el('div', 'hb-plot')
		card.appendChild(plot)
		redraws.push({ card, run: () => draw(chart, plot, period) })

		const details = el('details', 'hb-details')
		details.appendChild(el('summary', '', text.table))
		details.addEventListener('toggle', () => {
			if (details.open && !details.querySelector('table')) {
				const scroller = el('div', 'hb-table-scroll')
				scroller.appendChild(buildTable(chart))
				details.appendChild(scroller)
			}
		})
		card.appendChild(details)
		return card
	}

	/** The workouts of the period, most recent first. A missing figure leaves its cell empty. */
	const renderWorkouts = (list) => {
		if (!workouts) {
			return
		}
		const body = workouts.querySelector('tbody')
		body.textContent = ''
		workouts.hidden = list.length === 0
		list.forEach((workout) => {
			const row = el('tr')
			row.appendChild(el('td', '', timeFormat.format(new Date(workout.time * 1000))))
			row.appendChild(el('td', '', workout.sport))
			row.appendChild(el('td', 'hb-workout-name', workout.name))
			const number = (value, content) => row.appendChild(el('td', 'hb-number', value === null || value === undefined ? '' : content(value)))
			number(workout.duration, (value) => formatValue({ duration: true }, value))
			number(workout.distance, (value) => fill(text.kilometres, { value: formatNumber(value / 1000, 2) }))
			number(workout.heartRate, (value) => fill(text.beats, { value: formatNumber(value, 0) }))
			number(workout.calories, (value) => fill(text.kilocalories, { value: formatNumber(value, 0) }))
			body.appendChild(row)
		})
	}

	const sourcesBox = root.querySelector('.hb-sources')
	const hiddenSources = rememberedSet(HIDDEN_KEY)
	const openSections = rememberedSet(OPEN_KEY)
	let lastData = null

	/** A chart behind a closed "Other measures" has no width yet: it is drawn when shown. */
	const drawn = (entry) => {
		const fold = entry.fold
		if (!fold || fold.open) {
			entry.run()
		}
	}

	/** One button per source that has something in the period; all are on at first. */
	const renderSources = (list) => {
		if (!sourcesBox) {
			return
		}
		sourcesBox.textContent = ''
		sourcesBox.hidden = list.length < 2
		list.forEach((source) => {
			const button = el('button', 'hb-source')
			button.setAttribute('type', 'button')
			button.setAttribute('aria-pressed', String(!hiddenSources.has(source.id)))
			button.appendChild(el('span', 'hb-key hb-bg-' + (PROVIDER_SLOTS[source.id] || OTHER_SLOT)))
			button.appendChild(el('span', '', source.name))
			button.addEventListener('click', () => {
				if (hiddenSources.has(source.id)) {
					hiddenSources.delete(source.id)
				} else {
					hiddenSources.add(source.id)
				}
				// A page without any source says nothing: switching the last one off brings all back.
				if (list.every((one) => hiddenSources.has(one.id))) {
					hiddenSources.clear()
				}
				remember(HIDDEN_KEY, JSON.stringify(Array.from(hiddenSources)))
				render(lastData)
			})
			sourcesBox.appendChild(button)
		})
	}

	const render = (data) => {
		lastData = data
		redraws.length = 0
		sections.textContent = ''
		const sources = Array.isArray(data.sources) ? data.sources : []
		// A source hidden earlier may have nothing in this period: never hide everything.
		const allHidden = sources.length > 0 && sources.every((source) => hiddenSources.has(source.id))
		const visible = (provider) => allHidden || !hiddenSources.has(provider)
		if (allHidden) {
			hiddenSources.clear()
		}
		renderSources(sources)

		const list = (Array.isArray(data.workouts) ? data.workouts : []).filter((workout) => !workout.provider || visible(workout.provider))
		renderWorkouts(list)
		const period = { from: data.from, to: data.to }
		let cards = 0
		data.sections.forEach((section) => {
			const charts = section.charts
				.map((chart) => Object.assign({}, chart, { series: chart.series.filter((series) => visible(series.provider) && series.points.length > 0) }))
				.filter((chart) => chart.series.length > 0)
			if (charts.length === 0) {
				return
			}
			cards += charts.length
			// The main measures first; the others wait folded. A section always shows something.
			let main = charts.filter((chart) => chart.main)
			if (main.length === 0) {
				main = [charts[0]]
			}
			const others = charts.filter((chart) => !main.includes(chart))

			const block = el('section', 'hb-section')
			block.appendChild(el('h3', 'hb-section-title', section.title))
			const grid = el('div', 'hb-grid')
			main.forEach((chart) => grid.appendChild(buildCard(chart, period)))
			block.appendChild(grid)
			if (others.length > 0) {
				const fold = el('details', 'hb-more')
				fold.open = openSections.has(String(section.id))
				fold.appendChild(el('summary', '', fill(text.others, { count: others.length })))
				const more = el('div', 'hb-grid')
				const from = redraws.length
				others.forEach((chart) => more.appendChild(buildCard(chart, period)))
				const mine = redraws.slice(from)
				mine.forEach((entry) => {
					entry.fold = fold
				})
				fold.appendChild(more)
				fold.addEventListener('toggle', () => {
					if (fold.open) {
						openSections.add(String(section.id))
						mine.forEach(drawn)
					} else {
						openSections.delete(String(section.id))
					}
					remember(OPEN_KEY, JSON.stringify(Array.from(openSections)))
				})
				block.appendChild(fold)
			}
			sections.appendChild(block)
		})
		empty.hidden = cards > 0 || list.length > 0
		// Cards must be in the page before they are measured and drawn.
		redraws.forEach(drawn)
	}

	const buttons = Array.from(root.querySelectorAll('.hb-period'))
	const trendButtons = Array.from(root.querySelectorAll('.hb-trend'))
	let requested = 0
	let shown = 90
	// 0: values as measured. 1 to 3: light, medium or strong smoothing.
	let trend = 0
	const savedTrend = remembered(TREND_KEY, '0')
	if (trendButtons.some((button) => button.dataset.level === savedTrend)) {
		trend = Number(savedTrend)
	}

	const load = (days) => {
		shown = days
		buttons.forEach((button) => button.setAttribute('aria-pressed', String(Number(button.dataset.days) === days)))
		trendButtons.forEach((button) => button.setAttribute('aria-pressed', String(Number(button.dataset.level) === trend)))
		remember(STORAGE_KEY, String(days))
		const ticket = ++requested
		message.hidden = true
		// The previous charts stay in place, dimmed, until the new ones arrive.
		sections.classList.add('hb-loading')
		hb.request('GET', root.dataset.seriesUrl + '?days=' + encodeURIComponent(days) + (trend ? '&trend=' + trend : '')).then((data) => {
			if (ticket === requested) {
				render(data)
			}
		}).catch((error) => {
			// No measure in it: only the kind of failure, for whoever opens the console.
			console.error('Health Bridge:', error)
			if (ticket === requested) {
				message.textContent = text.failed
				message.hidden = false
			}
		}).finally(() => {
			if (ticket === requested) {
				sections.classList.remove('hb-loading')
			}
		})
	}

	buttons.forEach((button) => button.addEventListener('click', () => load(Number(button.dataset.days))))
	trendButtons.forEach((button) => button.addEventListener('click', () => {
		trend = Number(button.dataset.level)
		remember(TREND_KEY, String(trend))
		load(shown)
	}))

	let resizeTimer = 0
	window.addEventListener('resize', () => {
		window.clearTimeout(resizeTimer)
		resizeTimer = window.setTimeout(() => redraws.forEach(drawn), 150)
	})

	const saved = remembered(STORAGE_KEY, null)
	load(saved !== null && buttons.some((button) => button.dataset.days === saved) ? Number(saved) : 90)

	// A file sent from the settings is read in the background: say so here,
	// where its measures are awaited, and show them when they are in.
	const banner = root.querySelector('.hb-import')
	if (banner && root.dataset.importStatusUrl) {
		const RECENT = 86400
		const at = (seconds) => timeFormat.format(new Date((seconds || 0) * 1000))
		const say = (sentence) => {
			banner.textContent = sentence
			banner.hidden = sentence === ''
		}
		let waiting = false
		const check = () => {
			hb.request('GET', root.dataset.importStatusUrl).then((status) => {
				const recent = Date.now() / 1000 - (status.time || 0) < RECENT
				if (status.status === 'queued' || status.status === 'running') {
					waiting = true
					say(fill(text.importReading, { time: at(status.time) }))
					window.setTimeout(check, 15000)
				} else if (status.status === 'done' && (waiting || recent)) {
					say(fill(text.importDone, { date: at(status.time), added: status.added || 0 }))
					if (waiting) {
						waiting = false
						load(shown)
					}
				} else if (status.status === 'failed' && (waiting || recent)) {
					waiting = false
					say(fill(text.importFailed, { date: at(status.time) }))
				} else {
					say('')
				}
			}).catch(() => {
				// The charts matter more than this note: try again later, quietly.
				if (waiting) {
					window.setTimeout(check, 60000)
				}
			})
		}
		check()
	}
})
