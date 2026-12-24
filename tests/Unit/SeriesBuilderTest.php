<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Service\SeriesBuilder;
use PHPUnit\Framework\TestCase;

class SeriesBuilderTest extends TestCase {
	private DateTimeZone $paris;

	protected function setUp(): void {
		$this->paris = new DateTimeZone('Europe/Paris');
	}

	private function at(string $when): int {
		return (new DateTimeImmutable($when, $this->paris))->getTimestamp();
	}

	private function builder(string $from, string $to): SeriesBuilder {
		return new SeriesBuilder($this->at($from), $this->at($to), $this->paris);
	}

	/** @return array<string, array<string, mixed>> chart id => chart */
	private function charts(SeriesBuilder $builder): array {
		$charts = [];
		foreach ($builder->build() as $section) {
			foreach ($section['charts'] as $chart) {
				$charts[$chart['id']] = $chart + ['section' => $section['section']];
			}
		}
		return $charts;
	}

	public function testBucketsFollowTheLengthOfThePeriod(): void {
		$month = $this->builder('2026-10-28', '2026-11-27');
		self::assertSame('day', $month->totalBucket());
		self::assertNull($month->readingBucket());

		$year = $this->builder('2025-11-27', '2026-11-27');
		self::assertSame('week', $year->totalBucket());
		self::assertNull($year->readingBucket());

		$all = $this->builder('2019-03-03', '2026-11-27');
		self::assertSame('month', $all->totalBucket());
		self::assertSame('week', $all->readingBucket());
	}

	public function testReadingsKeepTheirTimeAndAreSorted(): void {
		$builder = $this->builder('2026-10-28', '2026-11-27 18:00');
		$builder->add(MeasureType::WEIGHT, 'withings', 72.4, $this->at('2026-11-26 07:30'));
		$builder->add(MeasureType::WEIGHT, 'withings', 72.9, $this->at('2026-11-20 07:10'));
		$builder->add(MeasureType::WEIGHT, 'withings', 80.0, $this->at('2026-09-01 07:00')); // before the period
		$builder->add('made_up_type', 'withings', 1.0, $this->at('2026-11-26 07:30'));

		$charts = $this->charts($builder);
		self::assertSame(['weight'], array_keys($charts));
		$weight = $charts['weight'];
		self::assertSame('body', $weight['section']);
		self::assertFalse($weight['total']);
		self::assertNull($weight['bucket']);
		self::assertSame('kg', $weight['unit']);
		self::assertSame([
			[$this->at('2026-11-20 07:10'), 72.9],
			[$this->at('2026-11-26 07:30'), 72.4],
		], $weight['series'][0]['points']);
		self::assertSame([$this->at('2026-11-26 07:30'), 72.4], $weight['series'][0]['latest']);
	}

	public function testDailyTotalsAddUpWithinADay(): void {
		$builder = $this->builder('2026-11-01', '2026-11-27 18:00');
		// A night and a nap that ends the same day.
		$builder->add(MeasureType::SLEEP_DURATION, 'withings', 25200.0, $this->at('2026-11-26 07:00'));
		$builder->add(MeasureType::SLEEP_DURATION, 'withings', 1800.0, $this->at('2026-11-26 15:00'));
		$builder->add(MeasureType::SLEEP_DURATION, 'withings', 27000.0, $this->at('2026-11-27 07:15'));

		$sleep = $this->charts($builder)['sleep_duration'];
		self::assertTrue($sleep['total']);
		self::assertSame('day', $sleep['bucket']);
		self::assertSame([
			[$this->at('2026-11-26 12:00'), 27000.0],
			[$this->at('2026-11-27 12:00'), 27000.0],
		], $sleep['series'][0]['points']);
		// The headline keeps the last value as measured, not the daily sum.
		self::assertSame([$this->at('2026-11-27 07:15'), 27000.0], $sleep['series'][0]['latest']);
	}

	public function testALongPeriodAveragesTotalsPerWeekFromMonday(): void {
		$builder = $this->builder('2026-06-01', '2026-11-27 18:00');
		// Monday 16 to Sunday 22 November: three days with data.
		$builder->add(MeasureType::STEPS, 'garmin', 6000.0, $this->at('2026-11-16 12:00'));
		$builder->add(MeasureType::STEPS, 'garmin', 9000.0, $this->at('2026-11-18 12:00'));
		$builder->add(MeasureType::STEPS, 'garmin', 12000.0, $this->at('2026-11-22 12:00'));
		// Monday 23: the next week.
		$builder->add(MeasureType::STEPS, 'garmin', 4000.0, $this->at('2026-11-23 12:00'));

		$steps = $this->charts($builder)['steps'];
		self::assertSame('week', $steps['bucket']);
		self::assertSame([
			[$this->at('2026-11-19 12:00'), 9000.0], // mean of the days that have data, placed mid-week
			[$this->at('2026-11-26 12:00'), 4000.0],
		], $steps['series'][0]['points']);
	}

	public function testAVeryLongPeriodAveragesPerMonthAndReadingsPerWeek(): void {
		$builder = $this->builder('2024-01-01', '2026-11-27 18:00');
		$builder->add(MeasureType::STEPS, 'withings', 5000.0, $this->at('2026-10-03 12:00'));
		$builder->add(MeasureType::STEPS, 'withings', 7000.0, $this->at('2026-10-29 12:00'));
		$builder->add(MeasureType::WEIGHT, 'withings', 72.0, $this->at('2026-11-16 07:00'));
		$builder->add(MeasureType::WEIGHT, 'withings', 73.0, $this->at('2026-11-20 07:00'));

		$charts = $this->charts($builder);
		self::assertSame('month', $charts['steps']['bucket']);
		self::assertSame([[$this->at('2026-10-15 12:00'), 6000.0]], $charts['steps']['series'][0]['points']);
		self::assertSame('week', $charts['weight']['bucket']);
		self::assertSame([[$this->at('2026-11-19 12:00'), 72.5]], $charts['weight']['series'][0]['points']);
	}

	public function testSourcesStaySeparateAndBloodPressureSharesOneChart(): void {
		$builder = $this->builder('2026-11-01', '2026-11-27 18:00');
		$builder->add(MeasureType::STEPS, 'withings', 8000.0, $this->at('2026-11-26 12:00'));
		$builder->add(MeasureType::STEPS, 'garmin', 8400.0, $this->at('2026-11-26 12:00'));
		$builder->add(MeasureType::BP_DIASTOLIC, 'withings', 82.0, $this->at('2026-11-26 08:00'));
		$builder->add(MeasureType::BP_SYSTOLIC, 'withings', 128.0, $this->at('2026-11-26 08:00'));

		$charts = $this->charts($builder);
		self::assertSame(['bp_systolic', 'steps'], array_keys($charts));
		self::assertSame(['garmin', 'withings'], array_column($charts['steps']['series'], 'provider'));
		self::assertSame(['bp_systolic', 'bp_diastolic'], $charts['bp_systolic']['types']);
		self::assertSame(['bp_systolic', 'bp_diastolic'], array_column($charts['bp_systolic']['series'], 'type'));
		self::assertSame('heart', $charts['bp_systolic']['section']);
	}

	public function testDaysFollowTheTimeZoneOfTheUser(): void {
		// 23:30 in Paris on the 26th is already the 27th in Tokyo.
		$tokyo = new DateTimeZone('Asia/Tokyo');
		$moment = $this->at('2026-11-26 23:30');
		$builder = new SeriesBuilder($this->at('2026-11-01'), $this->at('2026-11-28'), $tokyo);
		$builder->add(MeasureType::STEPS, 'withings', 100.0, $moment);

		$point = $this->charts($builder)['steps']['series'][0]['points'][0];
		self::assertSame('2026-11-27 12:00', (new DateTimeImmutable('@' . $point[0]))->setTimezone($tokyo)->format('Y-m-d H:i'));
	}

	public function testTheTrendViewSmoothsEachDayWithItsNeighbours(): void {
		$builder = new SeriesBuilder($this->at('2026-10-28'), $this->at('2026-11-27 18:00'), $this->paris, SeriesBuilder::TREND_MEDIUM);
		self::assertSame(7, $builder->trendWindow(MeasureType::WEIGHT));
		// A week at 70 kg with one day twice as high, then a lone day. The same for steps.
		foreach (['10', '11', '12', '13', '14', '15', '16'] as $day) {
			$builder->add(MeasureType::WEIGHT, 'withings', $day === '13' ? 140.0 : 70.0, $this->at('2026-11-' . $day . ' 12:00'));
			$builder->add(MeasureType::STEPS, 'garmin', $day === '13' ? 14000.0 : 7000.0, $this->at('2026-11-' . $day . ' 12:00'));
		}
		$builder->add(MeasureType::WEIGHT, 'withings', 30.0, $this->at('2026-11-22 12:00'));
		$builder->add(MeasureType::STEPS, 'garmin', 3000.0, $this->at('2026-11-22 12:00'));
		// Two readings on one day count as one day.
		$builder->add(MeasureType::FAT_RATIO, 'withings', 18.0, $this->at('2026-11-20 07:00'));
		$builder->add(MeasureType::FAT_RATIO, 'withings', 19.0, $this->at('2026-11-20 21:00'));
		$builder->add(MeasureType::FAT_RATIO, 'withings', 19.5, $this->at('2026-11-21 07:00'));

		$charts = $this->charts($builder);
		$weight = array_column($charts['weight']['series'][0]['points'], 1, 0);
		self::assertNull($charts['weight']['bucket']);
		self::assertSame(87.5, $weight[$this->at('2026-11-10 12:00')], 'near an end, fewer days within reach');
		self::assertSame(80.0, $weight[$this->at('2026-11-13 12:00')], 'the peak is spread over the week');
		self::assertSame(87.5, $weight[$this->at('2026-11-16 12:00')]);
		self::assertSame(30.0, $weight[$this->at('2026-11-22 12:00')], 'days without a measure are not zeros');
		self::assertCount(8, $weight);
		// The headline of the normal view is still there for who wants it.
		self::assertSame([$this->at('2026-11-22 12:00'), 30.0], $charts['weight']['series'][0]['latest']);

		self::assertSame([
			[$this->at('2026-11-20 12:00'), 19.0],
			[$this->at('2026-11-21 12:00'), 19.0],
		], $charts['fat_ratio']['series'][0]['points']);

		// What changes a lot from one day to the next is smoothed over twice as many days.
		self::assertSame(14, $builder->trendWindow(MeasureType::STEPS));
		$steps = array_column($charts['steps']['series'][0]['points'], 1, 0);
		self::assertSame('day', $charts['steps']['bucket']);
		self::assertSame(8000.0, $steps[$this->at('2026-11-10 12:00')], 'the whole week is within reach');
		self::assertSame(7375.0, $steps[$this->at('2026-11-16 12:00')], 'and so is the lone day, six days later');
		self::assertSame(5666.667, $steps[$this->at('2026-11-22 12:00')]);
	}

	public function testTheTrendWindowGrowsWithThePeriod(): void {
		self::assertNull($this->builder('2026-10-28', '2026-11-27')->trendWindow(MeasureType::WEIGHT));
		$trend = fn (string $from): SeriesBuilder => new SeriesBuilder($this->at($from), $this->at('2026-11-27'), $this->paris, SeriesBuilder::TREND_MEDIUM);
		$windows = static fn (SeriesBuilder $builder): array => array_map($builder->trendWindow(...), [MeasureType::WEIGHT, MeasureType::GIRTH_WAIST, MeasureType::RESTING_HEART_RATE, MeasureType::SLEEP_DURATION]);
		self::assertSame([7, 7, 14, 14], $windows($trend('2026-10-28')));
		self::assertSame([14, 14, 30, 30], $windows($trend('2026-08-29')));
		self::assertSame([30, 30, 60, 60], $windows($trend('2025-11-27')));
		self::assertSame([90, 90, 180, 180], $windows($trend('2019-03-03')));
		// One point per day up to a year: a line carries them.
		self::assertSame('day', $trend('2025-11-27')->totalBucket());
		self::assertNull($trend('2025-11-27')->readingBucket());
		self::assertSame('week', $trend('2019-03-03')->totalBucket());
		self::assertSame('week', $trend('2019-03-03')->readingBucket());
	}

	public function testTheLightTrendSmoothsOverHalfAsManyDays(): void {
		$light = fn (string $from): SeriesBuilder => new SeriesBuilder($this->at($from), $this->at('2026-11-27'), $this->paris, SeriesBuilder::TREND_LIGHT);
		$windows = static fn (SeriesBuilder $builder): array => [$builder->trendWindow(MeasureType::WEIGHT), $builder->trendWindow(MeasureType::RESTING_HEART_RATE)];
		self::assertSame([3, 7], $windows($light('2026-10-28')));
		self::assertSame([7, 14], $windows($light('2026-08-29')));
		self::assertSame([14, 30], $windows($light('2025-11-27')));
		self::assertSame([45, 90], $windows($light('2019-03-03')));
	}

	public function testTheStrongTrendIsACurveWithoutBumps(): void {
		$from = $this->at('2026-08-29');
		$to = $this->at('2026-11-27 18:00');
		$builder = new SeriesBuilder($from, $to, $this->paris, SeriesBuilder::TREND_STRONG);
		self::assertNull($builder->trendWindow(MeasureType::RESTING_HEART_RATE), 'no window of days to name');
		self::assertSame('day', $builder->totalBucket());
		self::assertNull($builder->readingBucket());

		// A resting heart rate that slowly goes down from 62 to 56, with jolts of up to 5 beats every day.
		mt_srand(7);
		for ($day = 0; $day < 90; $day++) {
			$jolt = mt_rand(-50, 50) / 10;
			$builder->add(MeasureType::RESTING_HEART_RATE, 'garmin', 62 - 6 * $day / 89 + $jolt, $from + $day * 86400 + 43200 + 7200);
			$builder->add(MeasureType::STEPS, 'garmin', 8000 + 40 * $day + 300 * $jolt, $from + $day * 86400 + 43200);
		}
		$charts = $this->charts($builder);
		foreach (['resting_heart_rate', 'steps'] as $id) {
			$values = array_column($charts[$id]['series'][0]['points'], 1);
			self::assertGreaterThan(40, count($values), $id);
			self::assertLessThanOrEqual(90, count($values), $id);
			// Count how often the curve changes direction: the daily values do it some sixty times.
			$turns = 0;
			$direction = 0;
			for ($i = 1; $i < count($values); $i++) {
				$now = $values[$i] <=> $values[$i - 1];
				if ($now !== 0 && $direction !== 0 && $now !== $direction) {
					$turns++;
				}
				$direction = $now !== 0 ? $now : $direction;
			}
			self::assertLessThanOrEqual(4, $turns, $id . ': a curve, not a saw');
		}
		$heart = array_column($charts['resting_heart_rate']['series'][0]['points'], 1);
		// It follows the slope to both ends instead of flattening there.
		self::assertEqualsWithDelta(62.0, $heart[0], 1.5);
		self::assertEqualsWithDelta(56.0, $heart[count($heart) - 1], 1.5);
		$times = array_column($charts['resting_heart_rate']['series'][0]['points'], 0);
		self::assertSame($this->at('2026-08-29 12:00'), $times[0]);
		self::assertSame($this->at('2026-11-26 12:00'), $times[count($times) - 1], 'from the first measure to the last');
	}

	public function testTheStrongTrendDoesNotInventWhatWasNeverMeasured(): void {
		$builder = new SeriesBuilder($this->at('2025-11-27'), $this->at('2026-11-27 18:00'), $this->paris, SeriesBuilder::TREND_STRONG);
		// One reading alone stays as it is.
		$builder->add(MeasureType::HEIGHT, 'withings', 1.8, $this->at('2026-06-01 08:00'));
		// Two weeks of weighings in winter, then nothing until two weeks in autumn.
		foreach (['2025-12-01', '2025-12-08', '2025-12-15', '2026-11-05', '2026-11-12', '2026-11-19'] as $i => $day) {
			$builder->add(MeasureType::WEIGHT, 'withings', $i < 3 ? 80.0 - $i : 70.0 + $i, $this->at($day . ' 07:00'));
		}
		$charts = $this->charts($builder);
		self::assertSame([[$this->at('2026-06-01 12:00'), 1.8]], $charts['height']['series'][0]['points']);

		$weight = $charts['weight']['series'][0]['points'];
		foreach ($weight as [$time, $value]) {
			self::assertGreaterThanOrEqual(73.0, $value, 'never beyond what was measured');
			self::assertLessThanOrEqual(80.0, $value);
			self::assertFalse($time > $this->at('2026-03-01') && $time < $this->at('2026-08-01'), 'nothing drawn in the middle of the gap');
		}
		self::assertGreaterThan(10, count($weight));
	}

	public function testTheMainMeasuresOfASectionBelongToIt(): void {
		self::assertSame(array_keys(MeasureType::SECTIONS), array_keys(MeasureType::MAIN));
		foreach (MeasureType::MAIN as $section => $types) {
			self::assertNotSame([], $types);
			self::assertSame([], array_diff($types, MeasureType::SECTIONS[$section]), $section);
		}
	}

	public function testEveryTypeBelongsToExactlyOneSection(): void {
		$placed = array_merge(...array_values(MeasureType::SECTIONS));
		self::assertSame([], array_diff(array_keys(MeasureType::UNITS), $placed));
		self::assertSame(count($placed), count(array_unique($placed)));
		self::assertSame(array_keys(MeasureType::SECTIONS), array_keys(MeasureType::SECTION_TITLES));
		self::assertSame([], array_diff(MeasureType::TOTALS, array_keys(MeasureType::UNITS)));
	}

	public function testLinkedSourcesAreDrawnAsOneLineAndNeverCountADayTwice(): void {
		$links = ['garmin' => ['garmin', 0], 'gadgetbridge' => ['garmin', 1]];
		$builder = new SeriesBuilder($this->at('2026-11-01'), $this->at('2026-11-27 18:00'), $this->paris, SeriesBuilder::TREND_NONE, $links);
		$builder->add(MeasureType::STEPS, 'garmin', 8000.0, $this->at('2026-11-20 12:00'));
		$builder->add(MeasureType::STEPS, 'garmin', 9000.0, $this->at('2026-11-21 12:00'));
		// The day of the change, both counted: the first source is kept.
		$builder->add(MeasureType::STEPS, 'gadgetbridge', 4000.0, $this->at('2026-11-21 12:00'));
		$builder->add(MeasureType::STEPS, 'gadgetbridge', 7000.0, $this->at('2026-11-22 12:00'));
		$builder->add(MeasureType::STEPS, 'withings', 5000.0, $this->at('2026-11-22 12:00'));

		$builder->add(MeasureType::RESTING_HEART_RATE, 'garmin', 52.0, $this->at('2026-11-21 08:00'));
		$builder->add(MeasureType::RESTING_HEART_RATE, 'gadgetbridge', 60.0, $this->at('2026-11-21 09:00'));
		$builder->add(MeasureType::RESTING_HEART_RATE, 'gadgetbridge', 54.0, $this->at('2026-11-23 08:00'));

		// A measure that only the second source has still goes on the shared line.
		$builder->add(MeasureType::WEIGHT, 'gadgetbridge', 72.0, $this->at('2026-11-23 07:00'));

		$charts = $this->charts($builder);
		self::assertSame(['garmin', 'withings'], array_column($charts[MeasureType::STEPS]['series'], 'provider'));
		self::assertSame([8000.0, 9000.0, 7000.0], array_column($charts[MeasureType::STEPS]['series'][0]['points'], 1));
		self::assertSame([$this->at('2026-11-22 12:00'), 7000.0], $charts[MeasureType::STEPS]['series'][0]['latest']);

		self::assertSame(['garmin'], array_column($charts[MeasureType::RESTING_HEART_RATE]['series'], 'provider'));
		self::assertSame([52.0, 54.0], array_column($charts[MeasureType::RESTING_HEART_RATE]['series'][0]['points'], 1));
		self::assertSame(54.0, $charts[MeasureType::RESTING_HEART_RATE]['series'][0]['latest'][1]);

		self::assertSame(['garmin'], array_column($charts[MeasureType::WEIGHT]['series'], 'provider'));

		// Without the link, each source has its own line.
		$apart = new SeriesBuilder($this->at('2026-11-01'), $this->at('2026-11-27 18:00'), $this->paris);
		$apart->add(MeasureType::STEPS, 'garmin', 8000.0, $this->at('2026-11-20 12:00'));
		$apart->add(MeasureType::STEPS, 'gadgetbridge', 7000.0, $this->at('2026-11-22 12:00'));
		self::assertSame(['gadgetbridge', 'garmin'], array_column($this->charts($apart)[MeasureType::STEPS]['series'], 'provider'));
	}
}
