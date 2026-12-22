/* Health Bridge: arithmetic of the charts. No DOM here, so it can be tested on its own. */
(function(root) {
	'use strict'

	const DAY = 86400

	/** Steps a duration axis may use, in seconds: 5 min to 2 days. */
	const DURATION_STEPS = [300, 600, 900, 1800, 3600, 7200, 10800, 14400, 21600, 43200, 86400, 172800]

	/** A round step (1, 2 or 5 times a power of ten) giving about `count` intervals over `span`. */
	function niceStep(span, count) {
		const raw = span / Math.max(1, count)
		if (!(raw > 0) || !isFinite(raw)) {
			return 1
		}
		const power = Math.pow(10, Math.floor(Math.log10(raw)))
		const unit = raw / power
		const nice = unit <= 1 ? 1 : unit <= 2 ? 2 : unit <= 5 ? 5 : 10
		return nice * power
	}

	function durationStep(span, count) {
		const raw = span / Math.max(1, count)
		for (const step of DURATION_STEPS) {
			if (step >= raw) {
				return step
			}
		}
		return niceStep(span / 3600, count) * 3600
	}

	/**
	 * Axis of values: a domain that starts and ends on a tick.
	 * `fromZero` is for columns, which must grow from zero.
	 */
	function valueAxis(min, max, options) {
		const opts = options || {}
		const count = opts.count || 4
		let low = opts.fromZero ? Math.min(0, min) : min
		let high = max
		if (!(high > low)) {
			// A flat series still needs some height around it.
			const pad = Math.abs(high) > 0 ? Math.abs(high) * 0.05 : 1
			low = opts.fromZero ? low : low - pad
			high = high + pad
		}
		const step = opts.duration ? durationStep(high - low, count) : niceStep(high - low, count)
		const first = Math.floor(low / step + 1e-9) * step
		const last = Math.ceil(high / step - 1e-9) * step
		const ticks = []
		for (let i = 0; first + i * step <= last + step * 1e-6 && i < 50; i++) {
			// Rounded to hide binary noise such as 0.30000000000000004.
			ticks.push(Math.round((first + i * step) * 1e6) / 1e6)
		}
		return { min: ticks[0], max: ticks[ticks.length - 1], step, ticks }
	}

	/** Linear scale from a domain to pixels. */
	function scale(d0, d1, r0, r1) {
		const span = d1 - d0 || 1
		return (value) => r0 + ((value - d0) / span) * (r1 - r0)
	}

	/** Index of the value of a sorted array that is closest to `target`. */
	function nearest(sorted, target) {
		if (sorted.length === 0) {
			return -1
		}
		let low = 0
		let high = sorted.length - 1
		while (high - low > 1) {
			const middle = (low + high) >> 1
			if (sorted[middle] <= target) {
				low = middle
			} else {
				high = middle
			}
		}
		return Math.abs(sorted[high] - target) < Math.abs(sorted[low] - target) ? high : low
	}

	/** Hours and minutes of a number of seconds. */
	function hoursMinutes(seconds) {
		const minutes = Math.round(seconds / 60)
		return { hours: Math.floor(minutes / 60), minutes: minutes % 60 }
	}

	/**
	 * Dates to label under a chart, in the time zone of the reader:
	 * days for a short period, first days of months or years beyond.
	 * Times are in seconds.
	 */
	function timeTicks(from, to, count) {
		const wanted = Math.max(2, count || 5)
		const days = (to - from) / DAY
		const ticks = []
		if (days <= 62) {
			const stepDays = Math.max(1, Math.ceil(days / wanted))
			const rounded = stepDays >= 5 ? 7 * Math.ceil(stepDays / 7) : stepDays
			const cursor = new Date(from * 1000)
			cursor.setHours(0, 0, 0, 0)
			if (cursor.getTime() / 1000 < from) {
				cursor.setDate(cursor.getDate() + 1)
			}
			for (let i = 0; cursor.getTime() / 1000 <= to && i < 100; i++) {
				ticks.push({ time: cursor.getTime() / 1000, kind: 'day' })
				cursor.setDate(cursor.getDate() + rounded)
			}
			return ticks
		}
		if (days <= 200 && wanted >= 6) {
			// A few months, and room asked for many dates: the 1st and the 15th of each month.
			const cursor = new Date(from * 1000)
			cursor.setHours(0, 0, 0, 0)
			cursor.setDate(1)
			for (let i = 0; cursor.getTime() / 1000 <= to && i < 100; i++) {
				if (cursor.getTime() / 1000 >= from) {
					ticks.push({ time: cursor.getTime() / 1000, kind: 'day' })
				}
				if (cursor.getDate() === 1) {
					cursor.setDate(15)
				} else {
					cursor.setDate(1)
					cursor.setMonth(cursor.getMonth() + 1)
				}
			}
			return ticks
		}
		const months = days / 30.44
		let stepMonths = 1
		for (const candidate of [1, 2, 3, 6, 12, 24, 60, 120]) {
			stepMonths = candidate
			if (months / candidate <= wanted) {
				break
			}
		}
		const start = new Date(from * 1000)
		const cursor = new Date(start.getFullYear(), start.getMonth(), 1)
		// Yearly labels fall on January, half-yearly ones on January and July, and so on.
		while (cursor.getMonth() % Math.min(stepMonths, 12) !== 0 || cursor.getTime() / 1000 < from) {
			cursor.setMonth(cursor.getMonth() + 1)
		}
		for (let i = 0; cursor.getTime() / 1000 <= to && i < 100; i++) {
			ticks.push({ time: cursor.getTime() / 1000, kind: stepMonths >= 12 ? 'year' : 'month' })
			cursor.setMonth(cursor.getMonth() + stepMonths)
		}
		return ticks
	}

	/**
	 * Path of a curve through points given in pixels, as [x, y] pairs: no
	 * corner where two segments meet. Each stretch leaves a point in the
	 * direction of its two neighbours (Catmull-Rom, written as Bézier curves).
	 */
	function smoothPath(points) {
		if (points.length === 0) {
			return ''
		}
		const fixed = (value) => value.toFixed(1)
		let path = 'M' + fixed(points[0][0]) + ',' + fixed(points[0][1])
		for (let i = 0; i < points.length - 1; i++) {
			const before = points[Math.max(0, i - 1)]
			const from = points[i]
			const to = points[i + 1]
			const after = points[Math.min(points.length - 1, i + 2)]
			path += ' C' + fixed(from[0] + (to[0] - before[0]) / 6) + ',' + fixed(from[1] + (to[1] - before[1]) / 6)
				+ ' ' + fixed(to[0] - (after[0] - from[0]) / 6) + ',' + fixed(to[1] - (after[1] - from[1]) / 6)
				+ ' ' + fixed(to[0]) + ',' + fixed(to[1])
		}
		return path
	}

	/**
	 * Which labels of an axis to write so that none touches another.
	 * `labels` are the candidates, as { centre, width } in pixels, in order.
	 * `taken` are stretches already used, as [start, end] (the two ends of
	 * the axis). Returns the indexes to keep: as many as fit, regularly
	 * spaced (every one, else every second one, and so on).
	 */
	function fitLabels(labels, taken, gap) {
		const space = gap === undefined ? 6 : gap
		const box = (label) => [label.centre - label.width / 2, label.centre + label.width / 2]
		const apart = (a, b) => a[1] + space <= b[0] || b[1] + space <= a[0]
		const free = []
		labels.forEach((label, index) => {
			if ((taken || []).every((stretch) => apart(box(label), stretch))) {
				free.push(index)
			}
		})
		for (let stride = 1; stride <= free.length; stride++) {
			let best = []
			for (let start = 0; start < stride; start++) {
				const kept = free.filter((index, rank) => rank % stride === start)
				const fits = kept.every((index, rank) => rank === 0 || apart(box(labels[kept[rank - 1]]), box(labels[index])))
				if (fits && kept.length > best.length) {
					best = kept
				}
			}
			if (best.length > 0) {
				return best
			}
		}
		return []
	}

	/** Length of a bucket in seconds, to size the columns. */
	function bucketSeconds(bucket) {
		return bucket === 'month' ? 30.44 * DAY : bucket === 'week' ? 7 * DAY : DAY
	}

	const api = { niceStep, durationStep, valueAxis, scale, nearest, hoursMinutes, timeTicks, bucketSeconds, smoothPath, fitLabels }
	root.HealthBridgeMath = api
	if (typeof module !== 'undefined' && module.exports) {
		module.exports = api
	}
})(typeof window !== 'undefined' ? window : globalThis)
