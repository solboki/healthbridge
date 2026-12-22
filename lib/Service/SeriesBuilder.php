<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Model\MeasureType;

/**
 * Turns stored measures into what the charts page draws.
 *
 * Readings (weight, blood pressure...) keep their own time. Totals of a day
 * or a night (steps, sleep...) are first added up per calendar day, then
 * averaged per week or per month when the period is long, so that a chart
 * never has to draw hundreds of columns.
 *
 * In trend view every type becomes one value per day, then each day takes
 * the mean of the measured days around it: the ups and downs of single days
 * fade and the direction shows. A day without a measure is never counted as
 * zero.
 *
 * Pure computation: no database, no translation, which makes it easy to test.
 */
class SeriesBuilder {
	public const BUCKET_DAY = 'day';
	public const BUCKET_WEEK = 'week';
	public const BUCKET_MONTH = 'month';

	/** Periods up to this many days show one column per day. */
	private const DAILY_UNTIL = 45;

	/** Periods up to this many days show one column per week, and every reading. */
	private const WEEKLY_UNTIL = 400;

	/**
	 * Width of the moving average of the trend view, in days, by length of
	 * the period. What the body is (weight, girths) moves slowly and needs
	 * little smoothing. What the body does (heart, activity, sleep, stress)
	 * changes a lot from one day to the next and needs twice as much.
	 */
	private const TREND_WINDOWS = [45 => 7, 120 => 14, 400 => 30];
	private const TREND_WINDOW_LONG = 90;
	private const TREND_WINDOWS_WIDE = [45 => 14, 120 => 30, 400 => 60];
	private const TREND_WINDOW_LONG_WIDE = 180;
	private const STEADY_SECTIONS = ['body', 'girth'];

	/** The two blood pressure values share one chart. */
	private const COMBINED = [
		MeasureType::BP_DIASTOLIC => MeasureType::BP_SYSTOLIC,
	];

	/** @var array<string, array<string, array<int, array{sum: float, count: int}>>> type => provider => day start => total */
	private array $days = [];

	/** @var array<string, array<string, list<array{0: int, 1: float}>>> type => provider => readings */
	private array $readings = [];

	/** @var array<string, array<string, array{0: int, 1: float}>> type => provider => latest value */
	private array $latest = [];

	public function __construct(
		private int $from,
		private int $to,
		private DateTimeZone $zone,
		private bool $trend = false,
	) {
	}

	/** Days the moving average of the trend view spans for a type; null outside the trend view. */
	public function trendWindow(string $type): ?int {
		if (!$this->trend) {
			return null;
		}
		$steady = false;
		foreach (self::STEADY_SECTIONS as $section) {
			$steady = $steady || in_array($type, MeasureType::SECTIONS[$section], true);
		}
		$days = ($this->to - $this->from) / 86400;
		foreach ($steady ? self::TREND_WINDOWS : self::TREND_WINDOWS_WIDE as $until => $window) {
			if ($days <= $until) {
				return $window;
			}
		}
		return $steady ? self::TREND_WINDOW_LONG : self::TREND_WINDOW_LONG_WIDE;
	}

	public function totalBucket(): string {
		$days = ($this->to - $this->from) / 86400;
		if ($this->trend) {
			// A smoothed line can carry one point per day much longer than columns can.
			return $days <= self::WEEKLY_UNTIL ? self::BUCKET_DAY : self::BUCKET_WEEK;
		}
		return $days <= self::DAILY_UNTIL ? self::BUCKET_DAY : ($days <= self::WEEKLY_UNTIL ? self::BUCKET_WEEK : self::BUCKET_MONTH);
	}

	/** Readings are only averaged (per week) over very long periods. */
	public function readingBucket(): ?string {
		return ($this->to - $this->from) / 86400 <= self::WEEKLY_UNTIL ? null : self::BUCKET_WEEK;
	}

	public function add(string $type, string $provider, float $value, int $measuredAt): void {
		if (!MeasureType::isKnown($type) || $measuredAt < $this->from || $measuredAt > $this->to) {
			return;
		}
		if (!isset($this->latest[$type][$provider]) || $measuredAt >= $this->latest[$type][$provider][0]) {
			$this->latest[$type][$provider] = [$measuredAt, $value];
		}
		if (in_array($type, MeasureType::TOTALS, true)) {
			$day = $this->startOf(self::BUCKET_DAY, $measuredAt);
			$this->days[$type][$provider][$day] ??= ['sum' => 0.0, 'count' => 0];
			$this->days[$type][$provider][$day]['sum'] += $value;
			$this->days[$type][$provider][$day]['count']++;
		} else {
			$this->readings[$type][$provider][] = [$measuredAt, $value];
		}
	}

	/**
	 * @return list<array{section: string, charts: list<array<string, mixed>>}>
	 */
	public function build(): array {
		$sections = [];
		foreach (MeasureType::SECTIONS as $section => $types) {
			$charts = [];
			foreach ($types as $type) {
				if (isset(self::COMBINED[$type])) {
					continue; // drawn on the chart of its companion
				}
				$members = array_merge([$type], array_keys(self::COMBINED, $type, true));
				$series = [];
				foreach ($members as $member) {
					foreach ($this->seriesOf($member) as $one) {
						$series[] = $one;
					}
				}
				if ($series === []) {
					continue;
				}
				$isTotal = in_array($type, MeasureType::TOTALS, true);
				$charts[] = [
					'id' => $type,
					'types' => $members,
					'unit' => MeasureType::UNITS[$type],
					'total' => $isTotal,
					'bucket' => $isTotal ? $this->totalBucket() : $this->readingBucket(),
					'series' => $series,
				];
			}
			if ($charts !== []) {
				$sections[] = ['section' => $section, 'charts' => $charts];
			}
		}
		return $sections;
	}

	/**
	 * @return list<array{type: string, provider: string, points: list<array{0: int, 1: float}>, latest: array{0: int, 1: float}}>
	 */
	private function seriesOf(string $type): array {
		$series = [];
		if (in_array($type, MeasureType::TOTALS, true)) {
			$bucket = $this->totalBucket();
			foreach ($this->days[$type] ?? [] as $provider => $days) {
				// One value per day first: two sleeps on the same day add up.
				$daily = [];
				foreach ($days as $day => $total) {
					$daily[] = [(int)$day, $total['sum']];
				}
				usort($daily, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
				$series[] = $this->entry($type, (string)$provider, $this->average($this->smooth($daily, $type), $bucket));
			}
		} else {
			$bucket = $this->readingBucket();
			foreach ($this->readings[$type] ?? [] as $provider => $points) {
				usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
				if ($this->trend) {
					// Several readings of one day count as one day.
					$points = $this->smooth($this->average($points, self::BUCKET_DAY), $type);
				}
				$series[] = $this->entry($type, (string)$provider, $bucket === null ? $points : $this->average($points, $bucket));
			}
		}
		usort($series, static fn (array $a, array $b): int => strcmp($a['provider'], $b['provider']));
		return $series;
	}

	/**
	 * @param list<array{0: int, 1: float}> $points
	 * @return array{type: string, provider: string, points: list<array{0: int, 1: float}>, latest: array{0: int, 1: float}}
	 */
	private function entry(string $type, string $provider, array $points): array {
		return [
			'type' => $type,
			'provider' => $provider,
			'points' => $points,
			'latest' => $this->latest[$type][$provider],
		];
	}

	/**
	 * Moving average: each point becomes the mean of the points at most half
	 * a window before or after it. Near both ends fewer days are within reach.
	 *
	 * @param list<array{0: int, 1: float}> $points one per day, oldest first
	 * @return list<array{0: int, 1: float}>
	 */
	private function smooth(array $points, string $type): array {
		$window = $this->trendWindow($type);
		if ($window === null) {
			return $points;
		}
		// Half a day more, so that the change of hour of a day never leaves a neighbour out.
		$reach = intdiv($window, 2) * 86400 + 43200;
		$smoothed = [];
		$count = count($points);
		$first = 0;
		$last = -1;
		$sum = 0.0;
		foreach ($points as [$time, ]) {
			while ($last + 1 < $count && $points[$last + 1][0] <= $time + $reach) {
				$sum += $points[++$last][1];
			}
			while ($points[$first][0] < $time - $reach) {
				$sum -= $points[$first++][1];
			}
			$smoothed[] = [$time, round($sum / ($last - $first + 1), 3)];
		}
		return $smoothed;
	}

	/**
	 * Mean of the points of each bucket, placed in the middle of the bucket.
	 *
	 * @param list<array{0: int, 1: float}> $points
	 * @return list<array{0: int, 1: float}>
	 */
	private function average(array $points, string $bucket): array {
		$sums = [];
		foreach ($points as [$time, $value]) {
			$start = $this->startOf($bucket, $time);
			$sums[$start] ??= [0.0, 0];
			$sums[$start][0] += $value;
			$sums[$start][1]++;
		}
		ksort($sums);
		$averaged = [];
		foreach ($sums as $start => [$sum, $count]) {
			$averaged[] = [$this->middleOf($bucket, (int)$start), round($sum / $count, 3)];
		}
		return $averaged;
	}

	private function startOf(string $bucket, int $time): int {
		$moment = (new DateTimeImmutable('@' . $time))->setTimezone($this->zone)->setTime(0, 0);
		return match ($bucket) {
			self::BUCKET_WEEK => $moment->modify('-' . ((int)$moment->format('N') - 1) . ' days')->getTimestamp(),
			self::BUCKET_MONTH => $moment->modify('first day of this month')->getTimestamp(),
			default => $moment->getTimestamp(),
		};
	}

	private function middleOf(string $bucket, int $start): int {
		$moment = (new DateTimeImmutable('@' . $start))->setTimezone($this->zone);
		return match ($bucket) {
			self::BUCKET_WEEK => $moment->modify('+3 days')->setTime(12, 0)->getTimestamp(),
			self::BUCKET_MONTH => $moment->modify('+14 days')->setTime(12, 0)->getTimestamp(),
			default => $moment->setTime(12, 0)->getTimestamp(),
		};
	}
}
