<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Import;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\WorkoutInfo;
use PDO;
use Throwable;

/**
 * Reads the database that the Gadgetbridge app exports (a SQLite file,
 * usually named Gadgetbridge.db).
 *
 * The file is opened read-only and only with the queries written here.
 * Tables are found by the names Gadgetbridge gives them. What every brand
 * stores the same way is read for every brand: stress, blood oxygen,
 * energy reserve, breathing, resting heart rate, heart rate variability,
 * sleep score, weight, blood pressure, heart rate and workouts. Steps,
 * distance, calories and the nights of sleep are read for Garmin watches
 * only, because each brand counts them in its own way.
 *
 * Reading the whole file again gives the same ids, so nothing is stored twice.
 */
final class GadgetbridgeReader {
	private const HEADER = "SQLite format 3\x00";
	/** Values of the SQLite driver of PDO. Their names changed with PHP 8.4; the numbers did not. */
	private const ATTR_OPEN_FLAGS = 1000;
	private const OPEN_READONLY = 1;
	/** Readings kept one by one (weight, blood pressure): no more than this. */
	private const MAX_READINGS = 200000;
	private const MAX_WORKOUTS = 50000;
	/** Garmin writes the start and the end of a night as this event. */
	private const GARMIN_SLEEP_EVENT = 74;
	/** Sleep levels of Garmin files: 1 awake, 2 light, 3 deep, 4 REM. */
	private const STAGE_TYPES = [
		1 => MeasureType::SLEEP_AWAKE_DURATION,
		2 => MeasureType::SLEEP_LIGHT_DURATION,
		3 => MeasureType::SLEEP_DEEP_DURATION,
		4 => MeasureType::SLEEP_REM_DURATION,
	];

	/**
	 * Tables that hold one kind of reading under the same column for every
	 * brand: end of the table name => [column, lowest, highest, what to keep].
	 */
	private const DAILY = [
		'_STRESS_SAMPLE' => ['STRESS', 1, 100, ['avg' => MeasureType::STRESS_AVG, 'max' => MeasureType::STRESS_MAX]],
		'_SPO2_SAMPLE' => ['SPO2', 50, 100, ['avg' => MeasureType::SPO2_DAY_AVG, 'min' => MeasureType::SPO2_DAY_MIN]],
		'_BODY_ENERGY_SAMPLE' => ['ENERGY', 0, 100, ['max' => MeasureType::BODY_BATTERY_HIGH, 'min' => MeasureType::BODY_BATTERY_LOW]],
		'_RESPIRATORY_RATE_SAMPLE' => ['RESPIRATORY_RATE', 4, 60, ['avg' => MeasureType::RESPIRATORY_RATE_DAY_AVG]],
		'_HEART_RATE_RESTING_SAMPLE' => ['HEART_RATE', 20, 250, ['last' => MeasureType::RESTING_HEART_RATE]],
		'_HRV_SUMMARY_SAMPLE' => ['LAST_NIGHT_AVERAGE', 1, 500, ['last' => MeasureType::HEART_RATE_VARIABILITY_SLEEP]],
		'_SLEEP_SCORE_SAMPLE' => ['SLEEP_SCORE', 1, 100, ['last' => MeasureType::SLEEP_SCORE]],
		'_SLEEP_STATS_SAMPLE' => ['SLEEP_SCORE', 1, 100, ['last' => MeasureType::SLEEP_SCORE]],
	];

	/**
	 * Sports of Gadgetbridge (its ActivityKind codes) => our codes.
	 * A sport that is not listed is stored as "other".
	 */
	private const SPORTS = [
		0x10 => 'running', 0x20 => 'walking', 0x40 => 'swimming', 0x80 => 'cycling', 0x100 => 'treadmill_running',
		0x200 => 'fitness_equipment', 0x400 => 'open_water_swimming', 0x800 => 'indoor_cycling', 0x1000 => 'elliptical',
		0x2000 => 'jump_rope', 0x4000 => 'yoga', 0x8000 => 'soccer', 0x10000 => 'indoor_rowing', 0x40000 => 'basketball',
		0x80000 => 'table_tennis', 0x100000 => 'badminton', 0x200000 => 'strength_training', 0x400000 => 'hiking',
		0x800000 => 'rock_climbing',
		0x04000001 => 'track_running', 0x04000003 => 'e_bike_fitness', 0x04000004 => 'cycling', 0x04000007 => 'fitness_equipment',
		0x04000008 => 'stair_climbing', 0x04000009 => 'pilates', 0x0400000a => 'lap_swimming', 0x0400000b => 'tennis',
		0x0400000d => 'table_tennis', 0x0400000f => 'fitness_equipment', 0x04000010 => 'cardio', 0x04000011 => 'breathwork',
		0x04000012 => 'indoor_walking', 0x04000013 => 'cross_country_skiing_ws', 0x04000014 => 'resort_skiing_snowboarding_ws',
		0x04000015 => 'resort_skiing_snowboarding_ws', 0x04000016 => 'rowing', 0x04000017 => 'mountaineering',
		0x04000019 => 'multi_sport', 0x0400001a => 'paddling', 0x04000020 => 'golf', 0x04000025 => 'inline_skating',
		0x04000026 => 'rock_climbing', 0x04000027 => 'indoor_climbing', 0x04000028 => 'bouldering', 0x0400002a => 'sailing',
		0x0400002b => 'sailing', 0x0400002c => 'ice_skating', 0x0400002e => 'snow_shoe_ws', 0x04000030 => 'stand_up_paddleboarding',
		0x04000031 => 'surfing', 0x04000034 => 'kayaking', 0x04000036 => 'windsurfing', 0x04000037 => 'kitesurfing',
		0x0400003a => 'boxing', 0x0400003b => 'stair_climbing', 0x04000045 => 'hiit', 0x04000048 => 'pickleball',
		0x04000049 => 'padel', 0x0400004a => 'squash', 0x04000050 => 'meditation', 0x04000055 => 'rugby', 0x04000056 => 'hockey',
		0x04000058 => 'volleyball', 0x0400005b => 'martial_arts', 0x0400005c => 'dance', 0x0400005d => 'elliptical',
		0x04000062 => 'hiit', 0x04000063 => 'strength_training', 0x04000067 => 'trail_running', 0x0400006a => 'strength_training',
		0x04000074 => 'stretching', 0x04000075 => 'gymnastics', 0x04000086 => 'dance', 0x04000088 => 'martial_arts',
		0x0400008e => 'horse_riding', 0x04000091 => 'stair_climbing', 0x04000099 => 'handball', 0x040000a2 => 'sailing',
		0x040000a8 => 'cross_country_skiing_ws', 0x040000b0 => 'indoor_running', 0x040000b1 => 'running', 0x040000b2 => 'walking',
		0x040000b3 => 'cycling', 0x040000d5 => 'speed_walking', 0x040000d9 => 'indoor_cycling', 0x040000db => 'stair_climbing',
		0x040000dd => 'stretching', 0x040000e2 => 'hiking', 0x040000ea => 'kayaking', 0x040000f0 => 'orienteering',
		0x040000f1 => 'hiking', 0x040000f2 => 'trail_running', 0x040000f4 => 'hiking', 0x04000101 => 'multi_sport',
		0x04000109 => 'strength_training', 0x04000117 => 'backcountry_skiing', 0x04000119 => 'cycling', 0x04000120 => 'cycling',
		0x04000122 => 'e_bike_mountain', 0x04000123 => 'gravel_cycling', 0x04000126 => 'mountain_biking', 0x04000128 => 'road_biking',
		0x04000130 => 'track_running', 0x04000132 => 'trail_running', 0x04000133 => 'indoor_running',
		0x04000134 => 'cross_country_skiing_ws', 0x04000135 => 'running', 0x0400013A => 'stretching',
	];

	/** Figures of a workout: our type => [keys Gadgetbridge may use, lowest, highest]. */
	private const WORKOUT_FIGURES = [
		MeasureType::WORKOUT_DISTANCE => [['distanceMeters'], 1, 2000000],
		MeasureType::WORKOUT_CALORIES => [['active_calories', 'caloriesBurnt'], 1, 50000],
		MeasureType::WORKOUT_ELEVATION_GAIN => [['elevationGain', 'ascentMeters', 'activityTotalAscent'], 1, 20000],
		MeasureType::WORKOUT_HEART_RATE_AVG => [['averageHR'], 20, 250],
		MeasureType::WORKOUT_HEART_RATE_MAX => [['maxHR'], 20, 250],
		MeasureType::WORKOUT_TRAINING_LOAD => [['training_load', 'currentWorkoutLoad'], 1, 5000],
	];

	private PDO $db;
	private DateTimeZone $zone;
	/** @var array<string, list<string>> table => columns */
	private array $tables = [];
	/** @var array<string, true> tables that were read */
	private array $read = [];
	/** @var list<MeasurePoint> */
	private array $points = [];
	/** Local time is this many seconds ahead of UTC between the two bounds below. */
	private int $offset = 0;
	private int $offsetFrom = PHP_INT_MAX;
	private int $offsetUntil = PHP_INT_MIN;

	/** True when the file starts like a SQLite database. */
	public static function recognizes(string $head): bool {
		return str_starts_with($head, self::HEADER);
	}

	/** False when this PHP cannot open a SQLite file. */
	public static function available(): bool {
		return extension_loaded('pdo_sqlite');
	}

	/**
	 * @param string $path local file
	 * @param DateTimeZone $zone where the days of the user begin and end
	 * @throws ImportException
	 */
	public function read(string $path, DateTimeZone $zone): ParsedFile {
		if (!self::available()) {
			throw new ImportException(ImportException::NO_SQLITE);
		}
		$this->zone = $zone;
		$this->tables = $this->read = $this->points = [];
		$this->offsetFrom = PHP_INT_MAX;
		$this->offsetUntil = PHP_INT_MIN;
		try {
			$this->db = $this->open($path);
			$this->db->exec('PRAGMA query_only = ON');
			// The file is data: what its views and triggers say is not to be run.
			$this->db->exec('PRAGMA trusted_schema = OFF');
			$this->listTables();
		} catch (ImportException $e) {
			throw $e;
		} catch (Throwable) {
			throw new ImportException(ImportException::UNREADABLE);
		}
		if (!isset($this->tables['DEVICE']) || !$this->hasHealthTable()) {
			throw new ImportException(ImportException::UNKNOWN_FORMAT);
		}

		$workouts = [];
		$partial = false;
		try {
			$this->activity();
			$this->dailyReadings();
			$this->garminSleep();
			$this->garminNaps();
			$this->weight();
			$this->bloodPressure();
			$workouts = $this->workouts();
		} catch (Throwable) {
			// A damaged file: keep what was read before the damage.
			$partial = true;
		}
		$unread = [];
		try {
			$unread = $this->unread();
		} catch (Throwable) {
			$partial = true;
		}
		unset($this->db);
		if ($this->points === [] && $workouts === []) {
			throw new ImportException($partial ? ImportException::UNREADABLE : ImportException::EMPTY);
		}
		return new ParsedFile(ImportSource::GADGETBRIDGE, $this->points, $workouts, $partial, $unread);
	}

	private function open(string $path): PDO {
		$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, self::ATTR_OPEN_FLAGS => self::OPEN_READONLY];
		try {
			// "immutable": nothing is written next to the file, not even a lock.
			return new PDO('sqlite:file:' . str_replace('%2F', '/', rawurlencode($path)) . '?immutable=1', null, null, $options);
		} catch (Throwable) {
			return new PDO('sqlite:' . $path, null, null, $options);
		}
	}

	private function listTables(): void {
		$names = $this->db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
		foreach ($names as $name) {
			// Names go into queries: only the plain ones Gadgetbridge writes.
			if (!is_string($name) || preg_match('/^[A-Z][A-Z0-9_]{0,63}$/', $name) !== 1) {
				continue;
			}
			$columns = [];
			foreach ($this->db->query('PRAGMA table_info("' . $name . '")')->fetchAll(PDO::FETCH_ASSOC) as $column) {
				$columns[] = strtoupper((string)$column['name']);
			}
			$this->tables[$name] = $columns;
		}
	}

	private function hasHealthTable(): bool {
		foreach ($this->tables as $name => $columns) {
			if ($name === 'BASE_ACTIVITY_SUMMARY' || (str_ends_with($name, '_SAMPLE') && in_array('TIMESTAMP', $columns, true))) {
				return true;
			}
		}
		return false;
	}

	/** @param list<string> $columns */
	private function has(string $table, array $columns): bool {
		return isset($this->tables[$table]) && array_diff($columns, $this->tables[$table]) === [];
	}

	/**
	 * Tables whose name ends a given way and that hold the given columns.
	 *
	 * @param list<string> $columns
	 * @return list<string>
	 */
	private function tablesLike(string $ending, array $columns): array {
		$found = [];
		foreach (array_keys($this->tables) as $name) {
			if (str_ends_with($name, $ending) && $this->has($name, $columns)) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/** Seconds, whether the table counts in seconds or in milliseconds. */
	private static function seconds(mixed $stamp): int {
		$value = (int)$stamp;
		return $value > 100000000000 ? intdiv($value, 1000) : $value;
	}

	/** Number of the local day a moment falls in (days since 1970). */
	private function day(int $time): int {
		if ($time < $this->offsetFrom || $time >= $this->offsetUntil) {
			$steps = $this->zone->getTransitions($time, $time + 400 * 86400);
			$this->offset = (int)($steps[0]['offset'] ?? 0);
			$this->offsetFrom = $time;
			$this->offsetUntil = isset($steps[1]) ? (int)$steps[1]['ts'] : $time + 400 * 86400;
		}
		return (int)floor(($time + $this->offset) / 86400);
	}

	private static function dayName(int $day): string {
		return gmdate('Y-m-d', $day * 86400);
	}

	/** Noon of a local day: where the value of a whole day is stamped. */
	private function noon(int $day): int {
		return (new DateTimeImmutable(self::dayName($day) . ' 12:00:00', $this->zone))->getTimestamp();
	}

	private function add(string $id, string $type, float $value, int $time): void {
		$this->points[] = new MeasurePoint($id, $type, $value, MeasureType::UNITS[$type], $time);
	}

	/**
	 * Heart rate of each day, from every brand. For Garmin, also the steps,
	 * the distance and the active calories: the watch counts them from
	 * midnight, so the total of a day is the highest count of that day.
	 * With two watches, the one that counted more gives the total.
	 */
	private function activity(): void {
		/** @var array<int, array{sum: int, n: int, min: int, max: int}> $heart */
		$heart = [];
		/** @var array<int, array{steps: int, cm: int, kcal: int}> $totals */
		$totals = [];
		foreach ($this->tablesLike('_ACTIVITY_SAMPLE', ['TIMESTAMP', 'HEART_RATE']) as $table) {
			$counted = $table === 'GARMIN_ACTIVITY_SAMPLE' && $this->has($table, ['STEPS']);
			$distance = $counted && $this->has($table, ['DISTANCE_CM']);
			$calories = $counted && $this->has($table, ['ACTIVE_CALORIES']);
			$rows = $this->db->query('SELECT TIMESTAMP, HEART_RATE, '
				. ($counted ? 'STEPS' : '0') . ', ' . ($distance ? 'DISTANCE_CM' : '0') . ', ' . ($calories ? 'ACTIVE_CALORIES' : '0')
				. ' FROM "' . $table . '" ORDER BY TIMESTAMP');
			$this->read[$table] = true;
			while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
				$time = self::seconds($row[0]);
				$rate = (int)$row[1];
				if ($rate >= 20 && $rate <= 250) {
					$day = $this->day($time);
					if (!isset($heart[$day])) {
						$heart[$day] = ['sum' => 0, 'n' => 0, 'min' => $rate, 'max' => $rate];
					}
					$heart[$day]['sum'] += $rate;
					$heart[$day]['n']++;
					$heart[$day]['min'] = min($heart[$day]['min'], $rate);
					$heart[$day]['max'] = max($heart[$day]['max'], $rate);
				}
				if ($counted) {
					// A count is what was reached at that moment: the one written at
					// midnight belongs to the day that just ended.
					$day = $this->day($time - 60);
					if (!isset($totals[$day])) {
						$totals[$day] = ['steps' => 0, 'cm' => 0, 'kcal' => 0];
					}
					$totals[$day]['steps'] = max($totals[$day]['steps'], (int)$row[2]);
					$totals[$day]['cm'] = max($totals[$day]['cm'], (int)$row[3]);
					$totals[$day]['kcal'] = max($totals[$day]['kcal'], (int)$row[4]);
				}
			}
		}
		foreach ($heart as $day => $stats) {
			$id = 'day-' . self::dayName($day);
			$noon = $this->noon($day);
			$this->add($id, MeasureType::HEART_RATE_DAY_AVG, round($stats['sum'] / $stats['n'], 1), $noon);
			$this->add($id, MeasureType::HEART_RATE_DAY_MIN, (float)$stats['min'], $noon);
			$this->add($id, MeasureType::HEART_RATE_DAY_MAX, (float)$stats['max'], $noon);
		}
		foreach ($totals as $day => $total) {
			$id = 'day-' . self::dayName($day);
			$noon = $this->noon($day);
			if ($total['steps'] > 0 && $total['steps'] < 300000) {
				$this->add($id, MeasureType::STEPS, (float)$total['steps'], $noon);
			}
			if ($total['cm'] > 0 && $total['cm'] < 50000000) {
				$this->add($id, MeasureType::DISTANCE, round($total['cm'] / 100, 1), $noon);
			}
			if ($total['kcal'] > 0 && $total['kcal'] < 30000) {
				$this->add($id, MeasureType::ACTIVE_CALORIES, (float)$total['kcal'], $noon);
			}
		}
	}

	/** Readings that every brand stores the same way, summed up per day. */
	private function dailyReadings(): void {
		/** @var array<string, array<int, array{sum: float, n: int, min: float, max: float, last: float, time: int}>> $days */
		$days = [];
		$keptBy = [];
		foreach (self::DAILY as $ending => [$column, $lowest, $highest, $kept]) {
			// Two tables may hold the same reading (one of the brand, one for all): one answer per day.
			$keptBy[$column] = $kept;
			foreach ($this->tablesLike($ending, ['TIMESTAMP', $column]) as $table) {
				$rows = $this->db->query('SELECT TIMESTAMP, "' . $column . '" FROM "' . $table . '" WHERE "' . $column . '" IS NOT NULL ORDER BY TIMESTAMP');
				$this->read[$table] = true;
				while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
					$value = (float)$row[1];
					if ($value < $lowest || $value > $highest) {
						continue;
					}
					$time = self::seconds($row[0]);
					$day = $this->day($time);
					$stats = $days[$column][$day] ?? ['sum' => 0.0, 'n' => 0, 'min' => $value, 'max' => $value, 'last' => $value, 'time' => $time];
					$stats['sum'] += $value;
					$stats['n']++;
					$stats['min'] = min($stats['min'], $value);
					$stats['max'] = max($stats['max'], $value);
					if ($time >= $stats['time']) {
						$stats['last'] = $value;
						$stats['time'] = $time;
					}
					$days[$column][$day] = $stats;
				}
			}
		}
		foreach ($days as $column => $perDay) {
			ksort($perDay);
			foreach ($perDay as $day => $stats) {
				$id = 'day-' . self::dayName($day);
				foreach ($keptBy[$column] as $what => $type) {
					if ($what === 'last') {
						// One reading a day: it keeps its own time.
						$this->add($id, $type, round($stats['last'], 1), $stats['time']);
					} else {
						$value = $what === 'avg' ? $stats['sum'] / $stats['n'] : $stats[$what];
						$this->add($id, $type, round($value, 1), $this->noon($day));
					}
				}
			}
		}
	}

	/**
	 * Nights of a Garmin watch. The watch writes when a night starts and when
	 * it ends; each line of the stages table closes a stage that began at the
	 * line before. One value per night, stamped at the wake-up.
	 */
	private function garminSleep(): void {
		if (!$this->has('GARMIN_EVENT_SAMPLE', ['TIMESTAMP', 'DEVICE_ID', 'EVENT', 'EVENT_TYPE'])) {
			return;
		}
		$this->read['GARMIN_EVENT_SAMPLE'] = true;
		$stageTables = [];
		foreach (['GARMIN_SLEEP_STAGE_SAMPLE', 'GARMIN_ESTIMATED_SLEEP_STAGE_SAMPLE'] as $table) {
			if ($this->has($table, ['TIMESTAMP', 'DEVICE_ID', 'STAGE'])) {
				$stageTables[] = $this->db->prepare('SELECT TIMESTAMP, STAGE FROM "' . $table . '" WHERE DEVICE_ID = ? AND TIMESTAMP >= ? AND TIMESTAMP <= ? ORDER BY TIMESTAMP');
				$this->read[$table] = true;
			}
		}
		$events = $this->db->query('SELECT DEVICE_ID, TIMESTAMP, EVENT_TYPE FROM GARMIN_EVENT_SAMPLE WHERE EVENT = ' . self::GARMIN_SLEEP_EVENT . ' ORDER BY DEVICE_ID, TIMESTAMP')->fetchAll(PDO::FETCH_NUM);
		$device = null;
		$start = null;
		$seen = [];
		foreach ($events as [$deviceId, $stamp, $kind]) {
			if ($deviceId !== $device) {
				$device = $deviceId;
				$start = null;
			}
			if ((int)$kind === 0) {
				$start = (int)$stamp;
				continue;
			}
			if ((int)$kind !== 1 || $start === null) {
				continue;
			}
			$from = self::seconds($start);
			$to = self::seconds($stamp);
			$rawFrom = $start;
			$start = null;
			if ($to <= $from || $to - $from > 86400 || isset($seen[$to])) {
				continue;
			}
			$seen[$to] = true;
			$spent = [];
			foreach ($stageTables as $query) {
				$query->execute([$deviceId, $rawFrom, (int)$stamp]);
				$previous = $from;
				foreach ($query->fetchAll(PDO::FETCH_NUM) as [$stageStamp, $stage]) {
					$until = self::seconds($stageStamp);
					$type = self::STAGE_TYPES[(int)$stage] ?? MeasureType::SLEEP_LIGHT_DURATION;
					$spent[$type] = ($spent[$type] ?? 0) + max(0, $until - $previous);
					$previous = $until;
				}
				if ($spent !== []) {
					// The stages of the watch come first; the estimated ones only without them.
					break;
				}
			}
			$id = 'sleep-' . $to;
			$this->add($id, MeasureType::SLEEP_TIME_IN_BED, (float)($to - $from), $to);
			if ($spent === []) {
				$this->add($id, MeasureType::SLEEP_DURATION, (float)($to - $from), $to);
				continue;
			}
			$asleep = 0;
			foreach ($spent as $type => $duration) {
				$this->add($id, $type, (float)$duration, $to);
				if ($type !== MeasureType::SLEEP_AWAKE_DURATION) {
					$asleep += $duration;
				}
			}
			$this->add($id, MeasureType::SLEEP_DURATION, (float)$asleep, $to);
		}
	}

	/** Naps of a Garmin watch: their total per day. */
	private function garminNaps(): void {
		if (!$this->has('GARMIN_NAP_SAMPLE', ['TIMESTAMP', 'END_TIMESTAMP'])) {
			return;
		}
		$this->read['GARMIN_NAP_SAMPLE'] = true;
		$days = [];
		foreach ($this->db->query('SELECT DISTINCT TIMESTAMP, END_TIMESTAMP FROM GARMIN_NAP_SAMPLE ORDER BY TIMESTAMP')->fetchAll(PDO::FETCH_NUM) as [$from, $to]) {
			$duration = self::seconds($to) - self::seconds($from);
			if ($duration > 0 && $duration <= 6 * 3600) {
				$day = $this->day(self::seconds($to));
				$days[$day] = ($days[$day] ?? 0) + $duration;
			}
		}
		foreach ($days as $day => $duration) {
			$this->add('day-' . self::dayName($day), MeasureType::NAP_DURATION, (float)$duration, $this->noon($day));
		}
	}

	private function weight(): void {
		$count = 0;
		$seen = [];
		foreach ($this->tablesLike('_WEIGHT_SAMPLE', ['TIMESTAMP', 'WEIGHT_KG']) as $table) {
			$rows = $this->db->query('SELECT TIMESTAMP, WEIGHT_KG FROM "' . $table . '" ORDER BY TIMESTAMP');
			$this->read[$table] = true;
			while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false && $count < self::MAX_READINGS) {
				$time = self::seconds($row[0]);
				$value = (float)$row[1];
				if ($value >= 1 && $value <= 500 && !isset($seen[$time])) {
					$seen[$time] = true;
					$this->add('weight-' . $time, MeasureType::WEIGHT, round($value, 2), $time);
					$count++;
				}
			}
		}
	}

	private function bloodPressure(): void {
		$count = 0;
		$seen = [];
		foreach ($this->tablesLike('_BLOOD_PRESSURE_SAMPLE', ['TIMESTAMP', 'BP_SYSTOLIC', 'BP_DIASTOLIC']) as $table) {
			$rows = $this->db->query('SELECT TIMESTAMP, BP_SYSTOLIC, BP_DIASTOLIC FROM "' . $table . '" ORDER BY TIMESTAMP');
			$this->read[$table] = true;
			while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false && $count < self::MAX_READINGS) {
				$time = self::seconds($row[0]);
				$high = (float)$row[1];
				$low = (float)$row[2];
				if ($high >= 50 && $high <= 300 && $low >= 20 && $low < $high && !isset($seen[$time])) {
					$seen[$time] = true;
					$this->add('bp-' . $time, MeasureType::BP_SYSTOLIC, $high, $time);
					$this->add('bp-' . $time, MeasureType::BP_DIASTOLIC, $low, $time);
					$count++;
				}
			}
		}
	}

	/**
	 * Workouts, from every brand. Their figures travel as points that carry
	 * the id of the workout.
	 *
	 * @return list<WorkoutInfo>
	 */
	private function workouts(): array {
		$table = 'BASE_ACTIVITY_SUMMARY';
		if (!$this->has($table, ['START_TIME', 'END_TIME', 'ACTIVITY_KIND'])) {
			return [];
		}
		$this->read[$table] = true;
		$name = $this->has($table, ['NAME']) ? 'NAME' : 'NULL';
		$data = $this->has($table, ['SUMMARY_DATA']) ? 'SUMMARY_DATA' : 'NULL';
		$rows = $this->db->query('SELECT START_TIME, END_TIME, ACTIVITY_KIND, ' . $name . ', ' . $data . ' FROM "' . $table . '" ORDER BY START_TIME');
		$workouts = [];
		while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false && count($workouts) < self::MAX_WORKOUTS) {
			$start = self::seconds($row[0]);
			$end = self::seconds($row[1]);
			$id = 'workout-' . $start;
			if ($start <= 0 || isset($workouts[$id])) {
				continue;
			}
			$label = is_string($row[3]) ? trim(mb_substr($row[3], 0, 120)) : '';
			$workouts[$id] = new WorkoutInfo($id, self::SPORTS[(int)$row[2]] ?? 'other', $label === '' ? null : $label, $start);

			$figures = is_string($row[4]) ? json_decode($row[4], true) : null;
			$figures = is_array($figures) ? $figures : [];
			$duration = self::figure($figures, ['activeSeconds']) ?? (float)($end - $start);
			if ($duration > 0 && $duration <= 7 * 86400) {
				$this->add($id, MeasureType::WORKOUT_DURATION, round($duration), $start);
			}
			foreach (self::WORKOUT_FIGURES as $type => [$keys, $lowest, $highest]) {
				$value = self::figure($figures, $keys);
				if ($value !== null && $value >= $lowest && $value <= $highest) {
					$this->add($id, $type, round($value, 1), $start);
				}
			}
		}
		return array_values($workouts);
	}

	/**
	 * One figure of a workout, in our unit. Gadgetbridge writes each figure
	 * as {"value": ..., "unit": "..."}.
	 *
	 * @param array<mixed> $figures
	 * @param list<string> $keys
	 */
	private static function figure(array $figures, array $keys): ?float {
		foreach ($keys as $key) {
			$entry = $figures[$key] ?? null;
			if (!is_array($entry) || !is_numeric($entry['value'] ?? null)) {
				continue;
			}
			$value = (float)$entry['value'];
			return match (is_string($entry['unit'] ?? null) ? strtolower($entry['unit']) : '') {
				'km' => $value * 1000,
				'cm' => $value / 100,
				'minutes', 'min' => $value * 60,
				'hours' => $value * 3600,
				'milliseconds', 'ms' => $value / 1000,
				default => $value,
			};
		}
		return null;
	}

	/**
	 * Tables of readings that hold lines and were not read.
	 * Names of tables only: never a value, never the name of a device.
	 *
	 * @return array<string, int>
	 */
	private function unread(): array {
		$unread = [];
		foreach ($this->tables as $name => $columns) {
			if (isset($this->read[$name]) || !str_ends_with($name, '_SAMPLE')) {
				continue;
			}
			$count = (int)$this->db->query('SELECT COUNT(*) FROM "' . $name . '"')->fetchColumn();
			if ($count > 0) {
				$unread[$name] = $count;
			}
		}
		arsort($unread);
		return $unread;
	}
}
