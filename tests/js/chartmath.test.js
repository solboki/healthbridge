// Run with: node tests/js/chartmath.test.js
'use strict'
const assert = require('node:assert/strict')
const math = require('../../js/chartmath.js')

// Round steps.
assert.equal(math.niceStep(100, 4), 50)
assert.equal(math.niceStep(7, 4), 2)
assert.equal(math.niceStep(0.3, 4), 0.1)
assert.equal(math.niceStep(0, 4), 1)

// A line does not have to start at zero; columns do.
assert.deepEqual(math.valueAxis(71.2, 73.9, { count: 4 }).ticks, [71, 72, 73, 74])
assert.deepEqual(math.valueAxis(3200, 11800, { fromZero: true, count: 4 }).ticks, [0, 5000, 10000, 15000])
const flat = math.valueAxis(52, 52, { count: 4 })
assert.ok(flat.min < 52 && flat.max > 52)
const zero = math.valueAxis(0, 0, { fromZero: true })
assert.ok(zero.min === 0 && zero.max > 0)
assert.ok(math.valueAxis(0.1, 0.3, { count: 4 }).ticks.every((tick) => String(tick).length < 6))

// Durations step by round amounts of time: here three hours.
assert.deepEqual(math.valueAxis(18000, 30600, { fromZero: true, duration: true, count: 4 }).ticks, [0, 10800, 21600, 32400])

// Scale and nearest.
const x = math.scale(0, 100, 50, 250)
assert.equal(x(0), 50)
assert.equal(x(50), 150)
assert.equal(math.nearest([], 5), -1)
assert.equal(math.nearest([10], 500), 0)
assert.equal(math.nearest([10, 20, 30], 24), 1)
assert.equal(math.nearest([10, 20, 30], 26), 2)
assert.equal(math.nearest([10, 20, 30], -5), 0)

assert.deepEqual(math.hoursMinutes(25320), { hours: 7, minutes: 2 })
assert.deepEqual(math.hoursMinutes(3599), { hours: 1, minutes: 0 })

// Date labels: a few of them, inside the period, in order.
const day = 86400
const to = Date.UTC(2026, 10, 27, 17) / 1000
for (const days of [30, 90, 365, 2800]) {
	const ticks = math.timeTicks(to - days * day, to, 5)
	assert.ok(ticks.length >= 2 && ticks.length <= 9, days + ' days: ' + ticks.length + ' labels')
	ticks.forEach((tick, index) => {
		assert.ok(tick.time >= to - days * day && tick.time <= to)
		assert.ok(index === 0 || tick.time > ticks[index - 1].time)
	})
}
assert.equal(math.timeTicks(to - 30 * day, to, 5)[0].kind, 'day')
assert.equal(math.timeTicks(to - 365 * day, to, 5)[0].kind, 'month')
assert.equal(math.timeTicks(to - 2800 * day, to, 5)[0].kind, 'year')

assert.equal(math.bucketSeconds('week'), 7 * day)
// A curve through points: starts on the first, ends on the last, one stretch per interval.
assert.equal(math.smoothPath([]), '')
assert.equal(math.smoothPath([[10, 20]]), 'M10.0,20.0')
const curve = math.smoothPath([[0, 0], [10, 10], [20, 0], [30, 10]])
assert.ok(curve.startsWith('M0.0,0.0 C'))
assert.ok(curve.endsWith(' 30.0,10.0'))
assert.equal(curve.split(' C').length - 1, 3)
// Points on a straight line give a straight line: every control point stays on it.
assert.equal(math.smoothPath([[0, 0], [30, 30], [60, 60]]), 'M0.0,0.0 C5.0,5.0 20.0,20.0 30.0,30.0 C40.0,40.0 55.0,55.0 60.0,60.0')

// Labels of an axis: none touches another, nor the two ends; as many as fit, regularly spaced.
const labelsAt = (centres, width) => centres.map((centre) => ({ centre, width }))
assert.deepEqual(math.fitLabels(labelsAt([50, 100, 150, 200], 30), [], 6), [0, 1, 2, 3])
assert.deepEqual(math.fitLabels(labelsAt([50, 100, 150, 200], 30), [[0, 40], [205, 250]], 6), [1, 2], 'the ends come first')
assert.deepEqual(math.fitLabels(labelsAt([50, 80, 110, 140, 170], 40), [], 6), [0, 2, 4], 'every second one')
assert.deepEqual(math.fitLabels(labelsAt([50, 80, 110, 140], 40), [[0, 35]], 6), [1, 3], 'the regular choice that keeps most')
assert.deepEqual(math.fitLabels(labelsAt([50], 30), [[0, 300]], 6), [])
assert.deepEqual(math.fitLabels([], [], 6), [])

console.log('chartmath: all checks passed')
