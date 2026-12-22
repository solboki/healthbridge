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
		$builder = new SeriesBuilder($this->at('2026-10-28'), $this->at('2026-11-27 18:00'), $this->paris, true);
		self::assertSame(7, $builder->trendWindow());
		// A week of 7000 steps with one day twice as high, then a lone day.
		foreach (['10', '11', '12', '13', '14', '15', '16'] as $day) {
			$builder->add(MeasureType::STEPS, 'garmin', $day === '13' ? 14000.0 : 7000.0, $this->at('2026-11-' . $day . ' 12:00'));
		}
		$builder->add(MeasureType::STEPS, 'garmin', 3000.0, $this->at('2026-11-22 12:00'));
		// Two weighings on one day count as one day.
		$builder->add(MeasureType::WEIGHT, 'withings', 72.0, $this->at('2026-11-20 07:00'));
		$builder->add(MeasureType::WEIGHT, 'withings', 73.0, $this->at('2026-11-20 21:00'));
		$builder->add(MeasureType::WEIGHT, 'withings', 73.5, $this->at('2026-11-21 07:00'));

		$charts = $this->charts($builder);
		$steps = array_column($charts['steps']['series'][0]['points'], 1, 0);
		self::assertSame('day', $charts['steps']['bucket']);
		self::assertSame(8750.0, $steps[$this->at('2026-11-10 12:00')], 'near an end, fewer days within reach');
		self::assertSame(8000.0, $steps[$this->at('2026-11-13 12:00')], 'the peak is spread over the week');
		self::assertSame(8750.0, $steps[$this->at('2026-11-16 12:00')]);
		self::assertSame(3000.0, $steps[$this->at('2026-11-22 12:00')], 'days without a measure are not zeros');
		self::assertCount(8, $steps);
		// The headline of the normal view is still there for who wants it.
		self::assertSame([$this->at('2026-11-22 12:00'), 3000.0], $charts['steps']['series'][0]['latest']);

		self::assertNull($charts['weight']['bucket']);
		self::assertSame([
			[$this->at('2026-11-20 12:00'), 73.0],
			[$this->at('2026-11-21 12:00'), 73.0],
		], $charts['weight']['series'][0]['points']);
	}

	public function testTheTrendWindowGrowsWithThePeriod(): void {
		self::assertNull($this->builder('2026-10-28', '2026-11-27')->trendWindow());
		$trend = fn (string $from): SeriesBuilder => new SeriesBuilder($this->at($from), $this->at('2026-11-27'), $this->paris, true);
		self::assertSame(14, $trend('2026-08-29')->trendWindow());
		self::assertSame(30, $trend('2025-11-27')->trendWindow());
		// One point per day up to a year: a line carries them.
		self::assertSame('day', $trend('2025-11-27')->totalBucket());
		self::assertNull($trend('2025-11-27')->readingBucket());
		self::assertSame(90, $trend('2019-03-03')->trendWindow());
		self::assertSame('week', $trend('2019-03-03')->totalBucket());
		self::assertSame('week', $trend('2019-03-03')->readingBucket());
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
}
