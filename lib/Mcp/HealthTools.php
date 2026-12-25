<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Mcp;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\Sport;
use OCA\HealthBridge\Service\WorkoutReader;
use Throwable;

/**
 * What an assistant can ask for. Every tool reads, none writes, and each
 * one only sees the measures of the account that was authenticated.
 *
 * Answers are tables (names of the columns once, then rows) rather than
 * one object per value: a long history costs the assistant far less to read.
 */
class HealthTools {
	private const MEASURES_DEFAULT = 1000;
	private const MEASURES_MAX = 5000;
	private const WORKOUTS_DEFAULT = 100;
	private const WORKOUTS_MAX = 500;
	private const SUMMARY_TYPES_MAX = 12;
	/** A summary longer than this is refused: a wider period is asked for. */
	private const SUMMARY_ROWS_MAX = 3000;
	private const CHUNK = 5000;
	private const PERIODS = ['day', 'week', 'month', 'year'];

	public function __construct(
		private MeasureMapper $measures,
		private WorkoutReader $workouts,
	) {
	}

	/**
	 * The tools, as the protocol lists them.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function describe(): array {
		$date = 'Date (YYYY-MM-DD, in the time zone of the user) or date and time (ISO 8601).';
		$readOnly = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
		return [
			[
				'name' => 'health_overview',
				'title' => 'Overview of the health data',
				'description' => 'What the user holds: every type of measure with its unit, how many values, first and last date, latest value and whether it is a total of a day or a reading; the sources; the time zone. Call this first: the other tools take the type names it gives.',
				'inputSchema' => ['type' => 'object', 'properties' => (object)[], 'additionalProperties' => false],
				'annotations' => $readOnly,
			],
			[
				'name' => 'health_summary',
				'title' => 'Summary of measures per period',
				'description' => 'Count, lowest, average, highest and sum of one or several types, per day, week, month or year, and per source. The right tool for trends and long periods. For a total of a day (steps, sleep duration...), "avg" is the average per day that has a value and "sum" the total of the period. Sources are kept apart because two of them may have counted the same day: never add them up.',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'types' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => self::SUMMARY_TYPES_MAX, 'description' => 'Type names, as health_overview gives them.'],
						'period' => ['type' => 'string', 'enum' => self::PERIODS, 'description' => 'Length of a row. Weeks start on Monday.'],
						'from' => ['type' => 'string', 'description' => $date . ' Inclusive. Default: the oldest value.'],
						'to' => ['type' => 'string', 'description' => $date . ' Inclusive. Default: now.'],
					],
					'required' => ['types', 'period'],
					'additionalProperties' => false,
				],
				'annotations' => $readOnly,
			],
			[
				'name' => 'health_measures',
				'title' => 'Values of one type of measure',
				'description' => 'The values of one type, one by one, oldest first, with their time and their source. For details over a short period; prefer health_summary for a long one. When "more" is true, call again with the next offset.',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'type' => ['type' => 'string', 'description' => 'Type name, as health_overview gives it.'],
						'from' => ['type' => 'string', 'description' => $date . ' Inclusive.'],
						'to' => ['type' => 'string', 'description' => $date . ' Inclusive.'],
						'source' => ['type' => 'string', 'description' => 'Keep one source only (withings, garmin, renpho, apple_health, gadgetbridge).'],
						'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MEASURES_MAX, 'description' => 'Default ' . self::MEASURES_DEFAULT . '.'],
						'offset' => ['type' => 'integer', 'minimum' => 0],
					],
					'required' => ['type'],
					'additionalProperties' => false,
				],
				'annotations' => $readOnly,
			],
			[
				'name' => 'health_workouts',
				'title' => 'Workouts',
				'description' => 'Workouts, most recent first, with their sport, their name and their figures (duration in seconds, distance in metres, heart rate, calories, elevation gain, training load, when the source gives them). When "more" is true, call again with the next offset.',
				'inputSchema' => [
					'type' => 'object',
					'properties' => [
						'from' => ['type' => 'string', 'description' => $date . ' Inclusive.'],
						'to' => ['type' => 'string', 'description' => $date . ' Inclusive.'],
						'sport' => ['type' => 'string', 'description' => 'Keep one sport only, by its code ("running", "cycling"...).'],
						'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::WORKOUTS_MAX, 'description' => 'Default ' . self::WORKOUTS_DEFAULT . '.'],
						'offset' => ['type' => 'integer', 'minimum' => 0],
					],
					'additionalProperties' => false,
				],
				'annotations' => $readOnly,
			],
		];
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 * @throws ToolException
	 */
	public function call(string $userId, string $name, array $arguments, DateTimeZone $zone): array {
		return match ($name) {
			'health_overview' => $this->overview($userId, $zone),
			'health_summary' => $this->summary($userId, $arguments, $zone),
			'health_measures' => $this->values($userId, $arguments, $zone),
			'health_workouts' => $this->workoutList($userId, $arguments, $zone),
			default => throw new ToolException('Unknown tool: ' . self::quote($name) . '.'),
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private function overview(string $userId, DateTimeZone $zone): array {
		$rows = [];
		foreach ($this->measures->summaryByType($userId) as $type => $held) {
			$rows[] = [
				$type,
				MeasureType::label($type),
				$held['unit'] !== '' ? $held['unit'] : (MeasureType::UNITS[$type] ?? ''),
				in_array($type, MeasureType::TOTALS, true) ? 'total' : 'reading',
				$held['count'],
				self::time($held['first'], $zone),
				self::time($held['last'], $zone),
				self::number($held['value']),
			];
		}
		return [
			'time_zone' => $zone->getName(),
			'now' => self::time(time(), $zone),
			'notes' => [
				'Units are UCUM codes: durations in seconds (s), distances in metres (m), masses in kilograms (kg).',
				'kind "total" is one value per day or per night (steps, sleep duration); kind "reading" is a measure taken at a moment (weight, blood pressure).',
				'Two sources may hold the same type over the same days: compare them, never add them up.',
			],
			'sources' => (object)$this->measures->countByProvider($userId),
			'columns' => ['type', 'label', 'unit', 'kind', 'count', 'first', 'last', 'latest_value'],
			'types' => $rows,
		];
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 * @throws ToolException
	 */
	private function summary(string $userId, array $arguments, DateTimeZone $zone): array {
		$types = $arguments['types'] ?? null;
		if (!is_array($types) || $types === [] || count($types) > self::SUMMARY_TYPES_MAX) {
			throw new ToolException('"types" must be a list of 1 to ' . self::SUMMARY_TYPES_MAX . ' type names.');
		}
		$types = array_values(array_unique(array_map(fn ($type): string => $this->type($type), $types)));
		$period = $arguments['period'] ?? null;
		if (!in_array($period, self::PERIODS, true)) {
			throw new ToolException('"period" must be one of: ' . implode(', ', self::PERIODS) . '.');
		}
		[$from, $to] = $this->range($arguments, $zone);

		$rows = [];
		$units = [];
		foreach ($types as $type) {
			/** @var array<string, array{0: int, 1: float, 2: float, 3: float}> $buckets count, lowest, highest, sum */
			$buckets = [];
			for ($offset = 0; ; $offset += self::CHUNK) {
				$chunk = $this->measures->findForUser($userId, $type, $from, $to, self::CHUNK, $offset);
				foreach ($chunk as $measure) {
					$units[$type] ??= $measure->getUnit();
					$value = (float)$measure->getValue();
					$key = self::bucket((int)$measure->getMeasuredAt(), $period, $zone) . "\n" . $measure->getProvider();
					if (isset($buckets[$key])) {
						$bucket = $buckets[$key];
						$buckets[$key] = [$bucket[0] + 1, min($bucket[1], $value), max($bucket[2], $value), $bucket[3] + $value];
					} else {
						$buckets[$key] = [1, $value, $value, $value];
					}
				}
				if (count($chunk) < self::CHUNK) {
					break;
				}
			}
			if (count($rows) + count($buckets) > self::SUMMARY_ROWS_MAX) {
				throw new ToolException('This summary would be longer than ' . self::SUMMARY_ROWS_MAX . ' rows. Ask for a longer "period" (week, month, year), fewer types or a shorter range of dates.');
			}
			ksort($buckets);
			foreach ($buckets as $key => [$count, $lowest, $highest, $sum]) {
				[$start, $source] = explode("\n", $key, 2);
				$rows[] = [$type, $start, $source, $count, self::number($lowest), self::number($sum / $count), self::number($highest), self::number($sum)];
			}
		}
		return [
			'period' => $period,
			'time_zone' => $zone->getName(),
			'units' => (object)$units,
			'columns' => ['type', 'period_start', 'source', 'count', 'min', 'avg', 'max', 'sum'],
			'rows' => $rows,
		];
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 * @throws ToolException
	 */
	private function values(string $userId, array $arguments, DateTimeZone $zone): array {
		$type = $this->type($arguments['type'] ?? null);
		[$from, $to] = $this->range($arguments, $zone);
		$limit = self::integer($arguments, 'limit', self::MEASURES_DEFAULT, 1, self::MEASURES_MAX);
		$offset = self::integer($arguments, 'offset', 0, 0, PHP_INT_MAX);
		$source = $arguments['source'] ?? null;
		if ($source !== null && !is_string($source)) {
			throw new ToolException('"source" must be a text.');
		}

		$found = $this->measures->findForUser($userId, $type, $from, $to, $limit, $offset);
		$rows = [];
		$unit = MeasureType::UNITS[$type] ?? '';
		foreach ($found as $measure) {
			$unit = $measure->getUnit();
			if ($source === null || $measure->getProvider() === $source) {
				$rows[] = [self::time((int)$measure->getMeasuredAt(), $zone), self::number((float)$measure->getValue()), $measure->getProvider()];
			}
		}
		return [
			'type' => $type,
			'unit' => $unit,
			'columns' => ['time', 'value', 'source'],
			'rows' => $rows,
			'offset' => $offset,
			'next_offset' => $offset + count($found),
			'more' => count($found) === $limit,
		];
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 * @throws ToolException
	 */
	private function workoutList(string $userId, array $arguments, DateTimeZone $zone): array {
		[$from, $to] = $this->range($arguments, $zone);
		$limit = self::integer($arguments, 'limit', self::WORKOUTS_DEFAULT, 1, self::WORKOUTS_MAX);
		$offset = self::integer($arguments, 'offset', 0, 0, PHP_INT_MAX);
		$sport = $arguments['sport'] ?? null;
		if ($sport !== null && !is_string($sport)) {
			throw new ToolException('"sport" must be a text.');
		}

		$found = $this->workouts->list($userId, $from, $to, $limit, $offset, true);
		$list = [];
		foreach ($found as $workout) {
			if ($sport !== null && $workout['sport'] !== $sport) {
				continue;
			}
			$figures = [];
			foreach ($workout['measures'] as $type => $figure) {
				$figures[$type] = ['value' => self::number($figure['value']), 'unit' => $figure['unit']];
			}
			$list[] = [
				'started_at' => self::time($workout['started_at'], $zone),
				'sport' => $workout['sport'],
				'sport_label' => Sport::label($workout['sport']),
				'name' => $workout['name'],
				'source' => $workout['provider'],
				'figures' => (object)$figures,
			];
		}
		return [
			'workouts' => $list,
			'offset' => $offset,
			'next_offset' => $offset + count($found),
			'more' => count($found) === $limit,
		];
	}

	/**
	 * @throws ToolException
	 */
	private function type(mixed $type): string {
		if (!is_string($type) || !MeasureType::isKnown($type)) {
			throw new ToolException('Unknown type' . (is_string($type) ? ' ' . self::quote($type) : '') . '. Call health_overview for the names of the types.');
		}
		return $type;
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return array{0: ?int, 1: ?int}
	 * @throws ToolException
	 */
	private function range(array $arguments, DateTimeZone $zone): array {
		$from = self::moment($arguments, 'from', false, $zone);
		$to = self::moment($arguments, 'to', true, $zone);
		if ($from !== null && $to !== null && $from > $to) {
			throw new ToolException('"from" is after "to".');
		}
		return [$from, $to];
	}

	/**
	 * A date alone covers the whole day: its first second for "from", its
	 * last one for "to".
	 *
	 * @param array<string, mixed> $arguments
	 * @throws ToolException
	 */
	private static function moment(array $arguments, string $name, bool $endOfDay, DateTimeZone $zone): ?int {
		$value = $arguments[$name] ?? null;
		if ($value === null || $value === '') {
			return null;
		}
		if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $value) === 1) {
			try {
				$moment = new DateTimeImmutable($value, $zone);
				if (strlen($value) === 10) {
					// "2026-02-31" is silently moved to March by PHP: refuse it instead.
					if ($moment->format('Y-m-d') !== $value) {
						throw new ToolException('"' . $name . '" is not a date of the calendar.');
					}
					$moment = $endOfDay ? $moment->setTime(23, 59, 59) : $moment;
				}
				return $moment->getTimestamp();
			} catch (ToolException $e) {
				throw $e;
			} catch (Throwable) {
				// Told below.
			}
		}
		throw new ToolException('"' . $name . '" must be a date (YYYY-MM-DD) or a date and time (ISO 8601).');
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @throws ToolException
	 */
	private static function integer(array $arguments, string $name, int $default, int $lowest, int $highest): int {
		$value = $arguments[$name] ?? null;
		if ($value === null) {
			return $default;
		}
		if (is_float($value) && floor($value) === $value) {
			$value = (int)$value;
		}
		if (!is_int($value) || $value < $lowest) {
			throw new ToolException('"' . $name . '" must be a whole number, ' . $lowest . ' or more.');
		}
		return min($value, $highest);
	}

	/** First day of the period a moment falls in, in the time zone of the user. */
	private static function bucket(int $timestamp, string $period, DateTimeZone $zone): string {
		$moment = (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone);
		return match ($period) {
			'week' => $moment->modify('monday this week')->format('Y-m-d'),
			'month' => $moment->format('Y-m-01'),
			'year' => $moment->format('Y-01-01'),
			default => $moment->format('Y-m-d'),
		};
	}

	private static function time(int $timestamp, DateTimeZone $zone): string {
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format('Y-m-d\TH:i:sP');
	}

	/** Four decimals are more than any device measures, and far fewer characters. */
	private static function number(float $value): int|float {
		$rounded = round($value, 4);
		return floor($rounded) === $rounded && abs($rounded) < 1e15 ? (int)$rounded : $rounded;
	}

	/** What the caller sent, safe to send back in a message. */
	private static function quote(string $text): string {
		return '"' . substr((string)preg_replace('/[^\w.-]/', '?', $text), 0, 60) . '"';
	}
}
