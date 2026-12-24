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
 * zero. The strong trend goes further: it draws the underlying curve, with
 * no bump left.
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
	private const TREND_UNTIL = [45, 120, 400];
	private const TREND_WINDOWS = [
		self::TREND_LIGHT => ['steady' => [3, 7, 14, 45], 'lively' => [7, 14, 30, 90]],
		self::TREND_MEDIUM => ['steady' => [7, 14, 30, 90], 'lively' => [14, 30, 60, 180]],
	];
	private const STEADY_SECTIONS = ['body', 'girth'];

	public const TREND_NONE = 0;
	public const TREND_LIGHT = 1;
	public const TREND_MEDIUM = 2;
	/** The underlying curve: no window of days, a bell-shaped weighting over the whole period. */
	public const TREND_STRONG = 3;

	/** The strong trend weighs the days around a date with a bell this wide: an eighth of the period. */
	private const STRONG_SPREAD = 8;
	private const STRONG_POINTS = 80;
	private const STRONG_BINS = 240;
	/** Further than this from any measure, the strong trend draws nothing rather than guess. */
	private const STRONG_MIN_WEIGHT = 0.6;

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
		private int $trend = self::TREND_NONE,
		/** @var array<string, array{0: string, 1: int}> source => the line it is drawn on, and its rank there */
		private array $links = [],
	) {
	}

	/**
	 * Days the moving average of the trend view spans for a type. Null
	 * outside the trend view, and for the strong trend, which has no window.
	 */
	public function trendWindow(string $type): ?int {
		if (!isset(self::TREND_WINDOWS[$this->trend])) {
			return null;
		}
		$steady = false;
		foreach (self::STEADY_SECTIONS as $section) {
			$steady = $steady || in_array($type, MeasureType::SECTIONS[$section], true);
		}
		$days = ($this->to - $this->from) / 86400;
		$windows = self::TREND_WINDOWS[$this->trend][$steady ? 'steady' : 'lively'];
		foreach (self::TREND_UNTIL as $rank => $until) {
			if ($days <= $until) {
				return $windows[$rank];
			}
		}
		return $windows[count(self::TREND_UNTIL)];
	}

	public function totalBucket(): string {
		$days = ($this->to - $this->from) / 86400;
		if ($this->trend === self::TREND_STRONG) {
			return self::BUCKET_DAY; // the curve has few points, whatever the period
		}
		if ($this->trend !== self::TREND_NONE) {
			// A smoothed line can carry one point per day much longer than columns can.
			return $days <= self::WEEKLY_UNTIL ? self::BUCKET_DAY : self::BUCKET_WEEK;
		}
		return $days <= self::DAILY_UNTIL ? self::BUCKET_DAY : ($days <= self::WEEKLY_UNTIL ? self::BUCKET_WEEK : self::BUCKET_MONTH);
	}

	/** Readings are only averaged (per week) over very long periods. */
	public function readingBucket(): ?string {
		if ($this->trend === self::TREND_STRONG) {
			return null;
		}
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
	 * The lines of a chart: a source alone, or the sources the user linked,
	 * the main one first. A line is named after the main source of its link
	 * even when that one measured nothing here, so that it keeps its colour.
	 *
	 * @param list<string> $providers
	 * @return array<string, list<string>>
	 */
	private function lines(array $providers): array {
		$lines = [];
		foreach ($providers as $provider) {
			[$line, $rank] = $this->links[$provider] ?? [$provider, 0];
			$lines[$line][$rank] = $provider;
		}
		foreach ($lines as $line => $members) {
			ksort($members);
			$lines[$line] = array_values($members);
		}
		return $lines;
	}

	/**
	 * @return list<array{type: string, provider: string, points: list<array{0: int, 1: float}>, latest: array{0: int, 1: float}}>
	 */
	private function seriesOf(string $type): array {
		$series = [];
		if (in_array($type, MeasureType::TOTALS, true)) {
			$bucket = $this->totalBucket();
			foreach ($this->lines(array_map('strval', array_keys($this->days[$type] ?? []))) as $line => $members) {
				// On a day that several linked sources counted, the first one is kept: adding them would count twice.
				$days = [];
				foreach ($members as $member) {
					$days += $this->days[$type][$member];
				}
				// One value per day first: two sleeps on the same day add up.
				$daily = [];
				foreach ($days as $day => $total) {
					$daily[] = [(int)$day, $total['sum']];
				}
				usort($daily, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
				$series[] = $this->entry($type, (string)$line, $members, $this->average($this->smooth($daily, $type), $bucket));
			}
		} else {
			$bucket = $this->readingBucket();
			foreach ($this->lines(array_map('strval', array_keys($this->readings[$type] ?? []))) as $line => $members) {
				$points = $this->readings[$type][$members[0]];
				if (count($members) > 1) {
					// The same rule for readings: a day belongs to the first linked source that measured it.
					$taken = [];
					$points = [];
					foreach ($members as $member) {
						$own = [];
						foreach ($this->readings[$type][$member] as $point) {
							$day = $this->startOf(self::BUCKET_DAY, $point[0]);
							if (!isset($taken[$day])) {
								$own[$day] = true;
								$points[] = $point;
							}
						}
						$taken += $own;
					}
				}
				usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
				if ($this->trend !== self::TREND_NONE) {
					// Several readings of one day count as one day.
					$points = $this->smooth($this->average($points, self::BUCKET_DAY), $type);
				}
				$series[] = $this->entry($type, (string)$line, $members, $bucket === null ? $points : $this->average($points, $bucket));
			}
		}
		usort($series, static fn (array $a, array $b): int => strcmp($a['provider'], $b['provider']));
		return $series;
	}

	/**
	 * @param list<string> $members the sources drawn on this line
	 * @param list<array{0: int, 1: float}> $points
	 * @return array{type: string, provider: string, points: list<array{0: int, 1: float}>, latest: array{0: int, 1: float}}
	 */
	private function entry(string $type, string $line, array $members, array $points): array {
		$latest = $this->latest[$type][$members[0]];
		foreach ($members as $member) {
			if ($this->latest[$type][$member][0] > $latest[0]) {
				$latest = $this->latest[$type][$member];
			}
		}
		return [
			'type' => $type,
			'provider' => $line,
			'points' => $points,
			'latest' => $latest,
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
		if ($this->trend === self::TREND_STRONG) {
			return $this->underlying($points);
		}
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
	 * The underlying curve of a series. At regular dates between the first
	 * and the last measure, a straight line is fitted to the measures around,
	 * each weighing less the further it is (a bell-shaped weight), and the
	 * curve takes the height of that line. The result has no bump of its own,
	 * and does not flatten near both ends as a plain average would.
	 *
	 * @param list<array{0: int, 1: float}> $points one per day, oldest first
	 * @return list<array{0: int, 1: float}>
	 */
	private function underlying(array $points): array {
		$count = count($points);
		if ($count < 2) {
			return $points;
		}
		$first = $points[0][0];
		$last = $points[$count - 1][0];
		$sigma = max(2 * 86400, ($this->to - $this->from) / self::STRONG_SPREAD);

		// Years of daily values are first gathered in at most a few hundred heaps.
		$width = max(86400, ($last - $first) / self::STRONG_BINS);
		$bins = [];
		$low = INF;
		$high = -INF;
		foreach ($points as [$time, $value]) {
			$bin = (int)floor(($time - $first) / $width);
			$bins[$bin] ??= [0.0, 0.0, 0];
			$bins[$bin][0] += $time;
			$bins[$bin][1] += $value;
			$bins[$bin][2]++;
			$low = min($low, $value);
			$high = max($high, $value);
		}
		$heaps = [];
		foreach ($bins as [$times, $values, $size]) {
			$heaps[] = [$times / $size, $values / $size, $size];
		}

		$curve = [];
		for ($step = 0; $step <= self::STRONG_POINTS; $step++) {
			$at = $first + ($last - $first) * $step / self::STRONG_POINTS;
			$s0 = $s1 = $s2 = $t0 = $t1 = 0.0;
			foreach ($heaps as [$time, $value, $size]) {
				$x = ($time - $at) / $sigma;
				if (abs($x) > 3) {
					continue;
				}
				$weight = $size * exp(-0.5 * $x * $x);
				$s0 += $weight;
				$s1 += $weight * $x;
				$s2 += $weight * $x * $x;
				$t0 += $weight * $value;
				$t1 += $weight * $x * $value;
			}
			if ($s0 < self::STRONG_MIN_WEIGHT) {
				continue; // a long stretch without a measure
			}
			$spread = $s0 * $s2 - $s1 * $s1;
			$height = $spread > 1e-9 * $s0 * $s0 ? ($s2 * $t0 - $s1 * $t1) / $spread : $t0 / $s0;
			// A fitted line may point beyond anything ever measured: it stops there.
			$curve[] = [(int)round($at), round(max($low, min($high, $height)), 3)];
		}
		return $curve;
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
