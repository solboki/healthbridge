<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Import;

use DOMElement;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\Sport;
use OCA\HealthBridge\Model\WorkoutInfo;
use XMLReader;
use ZipArchive;

/**
 * Reads the file made by "Export All Health Data" of the Apple Health app:
 * export.zip, or the export.xml it contains.
 *
 * The file holds millions of lines (a heart rate every few minutes, steps
 * by the minute). It is read as a stream and reduced on the way to what the
 * other sources give: one total per day, one sleep per night, and the
 * readings as they are (weight, blood pressure).
 *
 * Apple Health also holds copies of what other apps wrote into it. Lines
 * written by Withings or Garmin can be left out, since Health Bridge
 * already reads these two at the source.
 */
final class AppleHealthReader {
	/** Largest export.xml accepted once unpacked, in bytes. */
	private const MAX_XML_BYTES = 20 * 1024 * 1024 * 1024;

	private const QUANTITY = 'HKQuantityTypeIdentifier';
	private const SLEEP = 'HKCategoryTypeIdentifierSleepAnalysis';

	/** Readings kept one by one. @var array<string, array{0: string, 1: string}> Apple name => type, kind of unit */
	private const READINGS = [
		'BodyMass' => [MeasureType::WEIGHT, 'mass'],
		'LeanBodyMass' => [MeasureType::FAT_FREE_MASS, 'mass'],
		'BodyFatPercentage' => [MeasureType::FAT_RATIO, 'percent'],
		'BodyMassIndex' => [MeasureType::BMI, 'plain'],
		'Height' => [MeasureType::HEIGHT, 'length'],
		'BloodPressureSystolic' => [MeasureType::BP_SYSTOLIC, 'plain'],
		'BloodPressureDiastolic' => [MeasureType::BP_DIASTOLIC, 'plain'],
		'BodyTemperature' => [MeasureType::BODY_TEMPERATURE, 'temperature'],
		'AppleSleepingWristTemperature' => [MeasureType::SKIN_TEMPERATURE, 'temperature'],
		'VO2Max' => [MeasureType::VO2_MAX, 'plain'],
		'BloodGlucose' => [MeasureType::BLOOD_GLUCOSE, 'glucose'],
		'RestingHeartRate' => [MeasureType::RESTING_HEART_RATE, 'plain'],
	];

	/** Added up per day. @var array<string, array{0: string, 1: string}> */
	private const SUMS = [
		'StepCount' => [MeasureType::STEPS, 'plain'],
		'DistanceWalkingRunning' => [MeasureType::DISTANCE, 'length'],
		'FlightsClimbed' => [MeasureType::FLOORS_CLIMBED, 'plain'],
		'ActiveEnergyBurned' => [MeasureType::ACTIVE_CALORIES, 'energy'],
		'BasalEnergyBurned' => [MeasureType::RESTING_CALORIES, 'energy'],
		'AppleExerciseTime' => [MeasureType::ACTIVITY_MODERATE_DURATION, 'time'],
		'DietaryWater' => [MeasureType::WATER_INTAKE, 'volume'],
	];

	/**
	 * Reduced to an average, a lowest and a highest value per day.
	 *
	 * @var array<string, array{kind: string, avg: string, min?: string, max?: string}>
	 */
	private const STATS = [
		'HeartRate' => [
			'kind' => 'plain', 'avg' => MeasureType::HEART_RATE_DAY_AVG,
			'min' => MeasureType::HEART_RATE_DAY_MIN, 'max' => MeasureType::HEART_RATE_DAY_MAX,
		],
		'HeartRateVariabilitySDNN' => ['kind' => 'plain', 'avg' => MeasureType::HEART_RATE_VARIABILITY],
		'OxygenSaturation' => ['kind' => 'percent', 'avg' => MeasureType::SPO2_DAY_AVG, 'min' => MeasureType::SPO2_DAY_MIN],
		'RespiratoryRate' => ['kind' => 'plain', 'avg' => MeasureType::RESPIRATORY_RATE_SLEEP_AVG],
	];

	/** @var array<string, array<string, float>> kind of unit => unit as Apple writes it => factor to our unit */
	private const FACTORS = [
		'mass' => ['kg' => 1.0, 'g' => 0.001, 'lb' => 0.45359237, 'st' => 6.35029318, 'oz' => 0.028349523],
		'length' => ['m' => 1.0, 'cm' => 0.01, 'mm' => 0.001, 'km' => 1000.0, 'mi' => 1609.344, 'ft' => 0.3048, 'in' => 0.0254, 'yd' => 0.9144],
		'energy' => ['kcal' => 1.0, 'Cal' => 1.0, 'kJ' => 0.2390057, 'cal' => 0.001, 'J' => 0.0002390057],
		'time' => ['s' => 1.0, 'min' => 60.0, 'hr' => 3600.0, 'h' => 3600.0],
		'volume' => ['mL' => 1.0, 'L' => 1000.0, 'cL' => 10.0, 'dL' => 100.0, 'fl_oz_us' => 29.5735296, 'cup_us' => 236.588237, 'pt_us' => 473.176473],
	];

	/** @var array<string, string> end of the Apple name of a sport => our code */
	private const SPORTS = [
		'Running' => 'running',
		'Walking' => 'walking',
		'Hiking' => 'hiking',
		'Cycling' => 'cycling',
		'HandCycling' => 'cycling',
		'Swimming' => 'swimming',
		'TraditionalStrengthTraining' => 'strength_training',
		'FunctionalStrengthTraining' => 'strength_training',
		'CoreTraining' => 'strength_training',
		'HighIntensityIntervalTraining' => 'hiit',
		'CrossTraining' => 'cardio',
		'MixedCardio' => 'cardio',
		'MixedMetabolicCardioTraining' => 'cardio',
		'Elliptical' => 'elliptical',
		'StairClimbing' => 'stair_climbing',
		'Stairs' => 'stair_climbing',
		'StepTraining' => 'stair_climbing',
		'Rowing' => 'rowing',
		'Yoga' => 'yoga',
		'Pilates' => 'pilates',
		'MindAndBody' => 'meditation',
		'Flexibility' => 'stretching',
		'PreparationAndRecovery' => 'stretching',
		'Cooldown' => 'stretching',
		'Dance' => 'dance',
		'CardioDance' => 'dance',
		'SocialDance' => 'dance',
		'Boxing' => 'boxing',
		'Kickboxing' => 'boxing',
		'DownhillSkiing' => 'resort_skiing_snowboarding_ws',
		'Snowboarding' => 'resort_skiing_snowboarding_ws',
		'CrossCountrySkiing' => 'cross_country_skiing_ws',
		'Tennis' => 'tennis',
		'Badminton' => 'badminton',
		'Golf' => 'golf',
		'Soccer' => 'soccer',
		'Basketball' => 'basketball',
		'Climbing' => 'rock_climbing',
		'PaddleSports' => 'paddling',
		'Sailing' => 'sailing',
		'SwimBikeRun' => 'multi_sport',
		'Transition' => 'multi_sport',
		'Other' => 'other',
	];

	/** Names under which Withings and Garmin write into Apple Health. */
	private const CONNECTED_SOURCES = '/withings|health ?mate|garmin|^connect$/i';

	private bool $skipConnected = true;

	/** @var array<string, bool> source name => written by Withings or Garmin */
	private array $connected = [];
	/** @var array<string, array<int, float>> type => time => value */
	private array $readings = [];
	/** @var array<string, array<string, array<string, float>>> type => day => source => total */
	private array $sums = [];
	/** @var array<string, array<string, array{0: float, 1: int, 2: float, 3: float}>> Apple name => day => sum, count, lowest, highest */
	private array $stats = [];
	/** @var array<string, array<string, array<string, float>>> night => source => stage => seconds */
	private array $sleep = [];
	/** @var array<string, array<string, int>> night => source => end of the last period */
	private array $wake = [];
	/** @var array<string, int> day => offset to UTC in seconds, as written in the file */
	private array $offsets = [];
	/** @var array<string, array{0: float, 1: float}> day => active energy in kcal, exercise time in seconds, as totalled by Apple */
	private array $summaries = [];
	/** @var array<string, WorkoutInfo> */
	private array $workouts = [];
	/** @var array<string, array<string, float>> workout id => type => value */
	private array $workoutFigures = [];
	/** @var array<string, int> */
	private array $unread = [];

	/** True when the file starts like a ZIP archive or like the XML of Apple Health. */
	public static function recognizes(string $head): bool {
		return str_starts_with($head, "PK\x03\x04") || str_contains($head, '<HealthData') || str_contains($head, '<!DOCTYPE HealthData');
	}

	/**
	 * @param string $path local file: export.zip or export.xml
	 * @param bool $skipConnected leave out what Withings and Garmin wrote into Apple Health
	 * @throws ImportException
	 */
	public function read(string $path, bool $skipConnected = true): ParsedFile {
		$this->skipConnected = $skipConnected;
		$this->connected = $this->readings = $this->sums = $this->stats = $this->sleep = $this->wake = [];
		$this->offsets = $this->summaries = $this->workouts = $this->workoutFigures = $this->unread = [];

		$head = (string)file_get_contents($path, false, null, 0, 4);
		$uri = $head === "PK\x03\x04" ? $this->entryOfArchive($path) : $path;

		$before = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$reader = new XMLReader();
		// No network, no entity substitution: the file is data, never a program.
		if (!@$reader->open($uri, null, LIBXML_NONET | LIBXML_COMPACT)) {
			libxml_use_internal_errors($before);
			throw new ImportException(ImportException::UNREADABLE);
		}
		$lines = 0;
		$rootSeen = false;
		try {
			$more = @$reader->read();
			while ($more) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					$more = @$reader->read();
					continue;
				}
				$name = $reader->name;
				if ($name === 'Record') {
					$this->record($reader);
					$lines++;
					// Skip what hangs under a record (beat-by-beat details).
					$more = @$reader->next();
				} elseif ($name === 'Workout') {
					$node = @$reader->expand();
					if ($node instanceof DOMElement) {
						$this->workout($node);
					}
					$lines++;
					$more = @$reader->next();
				} elseif ($name === 'ActivitySummary') {
					$this->activitySummary($reader);
					$more = @$reader->next();
				} else {
					if ($name === 'HealthData') {
						$rootSeen = true;
					} elseif (!$rootSeen) {
						throw new ImportException(ImportException::UNKNOWN_FORMAT);
					}
					// The root, and groups such as a blood pressure reading made of two records.
					$more = @$reader->read();
				}
			}
			$damaged = libxml_get_last_error() !== false && libxml_get_last_error()->level === LIBXML_ERR_FATAL;
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors($before);
		}
		if (!$rootSeen) {
			throw new ImportException($damaged ? ImportException::UNREADABLE : ImportException::UNKNOWN_FORMAT);
		}
		if ($lines === 0 && $damaged) {
			throw new ImportException(ImportException::UNREADABLE);
		}

		$points = $this->points();
		if ($points === [] && !$damaged) {
			throw new ImportException(ImportException::EMPTY);
		}
		arsort($this->unread);
		return new ParsedFile(ImportSource::APPLE_HEALTH, $points, array_values($this->workouts), $damaged, $this->unread);
	}

	/**
	 * Address of the big XML file inside the archive. Its name follows the
	 * language of the phone ("export.xml", "exportation.xml"): take the
	 * largest XML file that is not the clinical document.
	 *
	 * @throws ImportException
	 */
	private function entryOfArchive(string $path): string {
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			throw new ImportException(ImportException::UNREADABLE);
		}
		$best = null;
		$bestSize = -1;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if ($stat === false) {
				continue;
			}
			$name = (string)$stat['name'];
			$base = strtolower(basename($name));
			if (!str_ends_with($base, '.xml') || str_contains($base, 'cda') || substr_count(trim($name, '/'), '/') > 1) {
				continue;
			}
			if ((int)$stat['size'] > $bestSize) {
				$best = $name;
				$bestSize = (int)$stat['size'];
			}
		}
		$zip->close();
		if ($best === null) {
			throw new ImportException(ImportException::UNKNOWN_FORMAT);
		}
		if ($bestSize > self::MAX_XML_BYTES) {
			throw new ImportException(ImportException::TOO_LARGE);
		}
		return 'zip://' . $path . '#' . $best;
	}

	private function record(XMLReader $reader): void {
		$type = (string)$reader->getAttribute('type');
		if ($type === self::SLEEP) {
			$this->sleepRecord($reader);
			return;
		}
		$short = str_starts_with($type, self::QUANTITY) ? substr($type, strlen(self::QUANTITY)) : '';
		$reading = self::READINGS[$short] ?? null;
		$sum = self::SUMS[$short] ?? null;
		$stat = self::STATS[$short] ?? null;
		if ($reading === null && $sum === null && $stat === null) {
			$name = $type === '' ? '(no type)' : substr($type, 0, 80);
			$this->unread[$name] = ($this->unread[$name] ?? 0) + 1;
			return;
		}
		$source = (string)$reader->getAttribute('sourceName');
		if ($this->isLeftOut($source)) {
			return;
		}
		$when = self::time((string)$reader->getAttribute('startDate'));
		$raw = $reader->getAttribute('value');
		if ($when === null || !is_numeric($raw)) {
			return;
		}
		$kind = $reading[1] ?? $sum[1] ?? $stat['kind'] ?? 'plain';
		$value = self::convert($kind, (float)$raw, (string)$reader->getAttribute('unit'));
		if ($value === null || !is_finite($value) || $value < 0) {
			return;
		}
		[$time, $offset, $day] = $when;

		if ($reading !== null) {
			$this->readings[$reading[0]][$time] = $value;
			return;
		}
		$this->offsets[$day] ??= $offset;
		if ($sum !== null) {
			$this->sums[$sum[0]][$day][$source] = ($this->sums[$sum[0]][$day][$source] ?? 0.0) + $value;
			return;
		}
		$known = $this->stats[$short][$day] ?? null;
		$this->stats[$short][$day] = $known === null
			? [$value, 1, $value, $value]
			: [$known[0] + $value, $known[1] + 1, min($known[2], $value), max($known[3], $value)];
	}

	private function sleepRecord(XMLReader $reader): void {
		$source = (string)$reader->getAttribute('sourceName');
		if ($this->isLeftOut($source)) {
			return;
		}
		$start = self::time((string)$reader->getAttribute('startDate'));
		$end = self::time((string)$reader->getAttribute('endDate'));
		if ($start === null || $end === null) {
			return;
		}
		$seconds = $end[0] - $start[0];
		if ($seconds <= 0 || $seconds > 86400) {
			return;
		}
		$value = (string)$reader->getAttribute('value');
		$stage = match (true) {
			str_ends_with($value, 'InBed') => 'bed',
			str_ends_with($value, 'Awake') => 'awake',
			str_ends_with($value, 'AsleepCore') => 'light',
			str_ends_with($value, 'AsleepDeep') => 'deep',
			str_ends_with($value, 'AsleepREM') => 'rem',
			str_contains($value, 'Asleep') => 'asleep',
			default => null,
		};
		if ($stage === null) {
			return;
		}
		// A night belongs to the day of the wake-up: what ends before 6 pm
		// counts for that day, what ends later counts for the next one.
		$night = gmdate('Y-m-d', $end[0] + $end[1] + 6 * 3600);
		$this->sleep[$night][$source][$stage] = ($this->sleep[$night][$source][$stage] ?? 0.0) + $seconds;
		if ($stage !== 'awake') {
			$this->wake[$night][$source] = max($this->wake[$night][$source] ?? 0, $end[0]);
		}
	}

	/** Totals of a day as Apple computes them, without double counting between the phone and the watch. */
	private function activitySummary(XMLReader $reader): void {
		$day = (string)$reader->getAttribute('dateComponents');
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
			return;
		}
		$energy = $reader->getAttribute('activeEnergyBurned');
		$exercise = $reader->getAttribute('appleExerciseTime');
		$kcal = is_numeric($energy) ? self::convert('energy', (float)$energy, (string)($reader->getAttribute('activeEnergyBurnedUnit') ?? 'kcal')) : null;
		$this->summaries[$day] = [$kcal ?? 0.0, is_numeric($exercise) ? (float)$exercise * 60 : 0.0];
	}

	private function workout(DOMElement $node): void {
		$source = $node->getAttribute('sourceName');
		$start = self::time($node->getAttribute('startDate'));
		if ($start === null || $this->isLeftOut($source)) {
			return;
		}
		$id = 'workout:' . $start[0];
		$figures = [];
		$duration = $node->getAttribute('duration');
		if (is_numeric($duration)) {
			$figures[MeasureType::WORKOUT_DURATION] = self::convert('time', (float)$duration, $node->getAttribute('durationUnit') ?: 'min');
		} else {
			$end = self::time($node->getAttribute('endDate'));
			$figures[MeasureType::WORKOUT_DURATION] = $end === null ? null : (float)($end[0] - $start[0]);
		}
		if (is_numeric($node->getAttribute('totalDistance'))) {
			$figures[MeasureType::WORKOUT_DISTANCE] = self::convert('length', (float)$node->getAttribute('totalDistance'), $node->getAttribute('totalDistanceUnit') ?: 'km');
		}
		if (is_numeric($node->getAttribute('totalEnergyBurned'))) {
			$figures[MeasureType::WORKOUT_CALORIES] = self::convert('energy', (float)$node->getAttribute('totalEnergyBurned'), $node->getAttribute('totalEnergyBurnedUnit') ?: 'kcal');
		}
		// Recent versions give the figures as statistics under the workout.
		foreach ($node->childNodes as $child) {
			if (!($child instanceof DOMElement) || $child->nodeName !== 'WorkoutStatistics') {
				continue;
			}
			$kind = $child->getAttribute('type');
			$unit = $child->getAttribute('unit');
			$total = is_numeric($child->getAttribute('sum')) ? (float)$child->getAttribute('sum') : null;
			if ($total !== null && $kind === self::QUANTITY . 'ActiveEnergyBurned') {
				$figures[MeasureType::WORKOUT_CALORIES] ??= self::convert('energy', $total, $unit);
			} elseif ($total !== null && str_starts_with($kind, self::QUANTITY . 'Distance')) {
				$figures[MeasureType::WORKOUT_DISTANCE] ??= self::convert('length', $total, $unit);
			} elseif ($kind === self::QUANTITY . 'HeartRate') {
				if (is_numeric($child->getAttribute('average'))) {
					$figures[MeasureType::WORKOUT_HEART_RATE_AVG] = round((float)$child->getAttribute('average'));
				}
				if (is_numeric($child->getAttribute('maximum'))) {
					$figures[MeasureType::WORKOUT_HEART_RATE_MAX] = round((float)$child->getAttribute('maximum'));
				}
			}
		}
		$figures = array_filter($figures, static fn (?float $value): bool => $value !== null && is_finite($value) && $value > 0);
		if ($figures === []) {
			return;
		}
		$apple = $node->getAttribute('workoutActivityType');
		$short = str_starts_with($apple, 'HKWorkoutActivityType') ? substr($apple, strlen('HKWorkoutActivityType')) : '';
		// A sport that is not listed keeps its Apple name: "WaterPolo" reads "water_polo".
		$sport = self::SPORTS[$short] ?? strtolower((string)preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $short));
		$this->workouts[$id] = new WorkoutInfo($id, Sport::code($sport), null, $start[0]);
		$this->workoutFigures[$id] = $figures;
	}

	private function isLeftOut(string $source): bool {
		if (!$this->skipConnected) {
			return false;
		}
		return $this->connected[$source] ??= preg_match(self::CONNECTED_SOURCES, $source) === 1;
	}

	/**
	 * @return list<MeasurePoint>
	 */
	private function points(): array {
		$points = [];
		$add = static function (string $id, string $type, float $value, int $time) use (&$points): void {
			$points[] = new MeasurePoint($id, $type, round($value, 2), MeasureType::UNITS[$type], $time);
		};

		foreach ($this->readings as $type => $values) {
			foreach ($values as $time => $value) {
				$add('r:' . $time, $type, $value, (int)$time);
			}
		}

		// Days Apple totalled itself. They may hold days no record mentions.
		foreach ($this->summaries as $day => [$kcal, $exercise]) {
			if ($kcal > 0) {
				$this->sums[MeasureType::ACTIVE_CALORIES][$day] = ['' => $kcal];
			}
			if ($exercise > 0) {
				$this->sums[MeasureType::ACTIVITY_MODERATE_DURATION][$day] = ['' => $exercise];
			}
		}
		foreach ($this->sums as $type => $days) {
			foreach ($days as $day => $bySource) {
				// The phone and the watch both count the steps of a walk.
				// Adding them up would count it twice: keep the source that
				// counted the most that day.
				$add('day:' . $day, $type, max($bySource), $this->noon((string)$day));
			}
		}
		foreach ($this->stats as $short => $days) {
			$targets = self::STATS[$short];
			foreach ($days as $day => [$sum, $count, $low, $high]) {
				$noon = $this->noon((string)$day);
				$add('day:' . $day, $targets['avg'], $sum / $count, $noon);
				if (isset($targets['min'])) {
					$add('day:' . $day, $targets['min'], $low, $noon);
				}
				if (isset($targets['max'])) {
					$add('day:' . $day, $targets['max'], $high, $noon);
				}
			}
		}

		foreach ($this->sleep as $night => $bySource) {
			$id = 'sleep:' . $night;
			$asleep = static fn (array $s): float => ($s['asleep'] ?? 0.0) + ($s['light'] ?? 0.0) + ($s['deep'] ?? 0.0) + ($s['rem'] ?? 0.0);
			// Several apps may describe the same night: keep the one that saw the most sleep.
			$best = null;
			foreach ($bySource as $source => $stages) {
				if ($best === null || $asleep($stages) > $asleep($bySource[$best])) {
					$best = $source;
				}
			}
			$stages = $bySource[$best];
			$wake = max($this->wake[$night] ?? [0]);
			if ($wake <= 0) {
				continue;
			}
			$bed = max(array_map(static fn (array $s): float => $s['bed'] ?? 0.0, $bySource));
			if ($asleep($stages) > 0) {
				$wake = $this->wake[$night][$best] ?? $wake;
				$add($id, MeasureType::SLEEP_DURATION, $asleep($stages), $wake);
				if (($stages['light'] ?? 0) + ($stages['deep'] ?? 0) + ($stages['rem'] ?? 0) > 0) {
					$add($id, MeasureType::SLEEP_LIGHT_DURATION, $stages['light'] ?? 0.0, $wake);
					$add($id, MeasureType::SLEEP_DEEP_DURATION, $stages['deep'] ?? 0.0, $wake);
					$add($id, MeasureType::SLEEP_REM_DURATION, $stages['rem'] ?? 0.0, $wake);
					$add($id, MeasureType::SLEEP_AWAKE_DURATION, $stages['awake'] ?? 0.0, $wake);
				}
			}
			if ($bed > 0) {
				$add($id, MeasureType::SLEEP_TIME_IN_BED, $bed, $wake);
			}
		}

		foreach ($this->workoutFigures as $id => $figures) {
			foreach ($figures as $type => $value) {
				$add($id, $type, $value, $this->workouts[$id]->startedAt);
			}
		}
		return $points;
	}

	/** Noon of a day, in the time zone the file was written in. */
	private function noon(string $day): int {
		return (int)gmmktime(12, 0, 0, (int)substr($day, 5, 2), (int)substr($day, 8, 2), (int)substr($day, 0, 4)) - ($this->offsets[$day] ?? 0);
	}

	/**
	 * A date as Apple writes it: "2024-01-15 07:32:10 +0100".
	 *
	 * @return ?array{0: int, 1: int, 2: string} time, offset to UTC in seconds, local day
	 */
	public static function time(string $date): ?array {
		if (strlen($date) !== 25 || $date[4] !== '-' || $date[10] !== ' ' || $date[19] !== ' ' || ($date[20] !== '+' && $date[20] !== '-')) {
			return null;
		}
		$offset = ((int)substr($date, 21, 2) * 3600 + (int)substr($date, 23, 2) * 60) * ($date[20] === '-' ? -1 : 1);
		$local = gmmktime(
			(int)substr($date, 11, 2), (int)substr($date, 14, 2), (int)substr($date, 17, 2),
			(int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4),
		);
		if ($local === false || $local < 0) {
			return null;
		}
		return [$local - $offset, $offset, substr($date, 0, 10)];
	}

	/** A value in our unit, or null when the unit is not one we know. */
	public static function convert(string $kind, float $value, string $unit): ?float {
		switch ($kind) {
			case 'plain':
				return $value;
			case 'percent':
				// Apple writes 23 % as 0.23.
				return $value <= 1.0 ? $value * 100 : $value;
			case 'temperature':
				return match ($unit) {
					'degC' => $value,
					'degF' => ($value - 32) / 1.8,
					'K' => $value - 273.15,
					default => null,
				};
			case 'glucose':
				if (str_starts_with($unit, 'mmol')) {
					return $value;
				}
				return $unit === 'mg/dL' ? $value / 18.016 : null;
			default:
				$factor = self::FACTORS[$kind][$unit] ?? null;
				return $factor === null ? null : $value * $factor;
		}
	}
}
