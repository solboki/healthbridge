<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Import\GadgetbridgeReader;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Import\ParsedFile;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Model\MeasureType;
use PDO;
use PHPUnit\Framework\TestCase;

class GadgetbridgeReaderTest extends TestCase {
	private string $path = '';
	private DateTimeZone $paris;

	protected function setUp(): void {
		if (!GadgetbridgeReader::available()) {
			self::markTestSkipped('This PHP has no pdo_sqlite module.');
		}
		$this->paris = new DateTimeZone('Europe/Paris');
		$this->path = (string)tempnam(sys_get_temp_dir(), 'hbgb');
	}

	protected function tearDown(): void {
		if ($this->path !== '') {
			@unlink($this->path);
		}
	}

	/** Seconds of a local time in Paris. */
	private function at(string $local): int {
		return (new DateTimeImmutable($local, $this->paris))->getTimestamp();
	}

	/**
	 * A small database with the tables of Gadgetbridge.
	 *
	 * @param list<string> $statements
	 */
	private function database(array $statements): void {
		$db = new PDO('sqlite:' . $this->path);
		$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$db->exec('CREATE TABLE DEVICE (_id INTEGER PRIMARY KEY, NAME TEXT NOT NULL, MANUFACTURER TEXT NOT NULL, IDENTIFIER TEXT NOT NULL)');
		$db->exec("INSERT INTO DEVICE VALUES (1, 'Watch of the tester', 'Garmin', 'AA:BB:CC:DD:EE:FF')");
		foreach ($statements as $statement) {
			$db->exec($statement);
		}
		unset($db);
	}

	private const ACTIVITY = 'CREATE TABLE GARMIN_ACTIVITY_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, '
		. 'RAW_INTENSITY INTEGER NOT NULL, STEPS INTEGER NOT NULL, RAW_KIND INTEGER NOT NULL, HEART_RATE INTEGER NOT NULL, '
		. 'DISTANCE_CM INTEGER NOT NULL, ACTIVE_CALORIES INTEGER NOT NULL, PRIMARY KEY (TIMESTAMP, DEVICE_ID))';

	private function activity(string $local, int $steps, int $heartRate, int $cm = 0, int $kcal = 0): string {
		return sprintf('INSERT INTO GARMIN_ACTIVITY_SAMPLE VALUES (%d, 1, 1, 0, %d, 0, %d, %d, %d)', $this->at($local), $steps, $heartRate, $cm, $kcal);
	}

	/**
	 * @return array<string, array{value: float, time: int}> "id type" => point
	 */
	private static function byKey(ParsedFile $parsed): array {
		$points = [];
		foreach ($parsed->points as $point) {
			self::assertArrayNotHasKey($point->externalId . ' ' . $point->type, $points, 'the same value twice');
			self::assertSame(MeasureType::UNITS[$point->type], $point->unit);
			$points[$point->externalId . ' ' . $point->type] = ['value' => $point->value, 'time' => $point->measuredAt];
		}
		return $points;
	}

	public function testTheFileIsRecognizedByItsFirstBytes(): void {
		$this->database([]);
		self::assertTrue(GadgetbridgeReader::recognizes((string)file_get_contents($this->path, false, null, 0, 100)));
		self::assertFalse(GadgetbridgeReader::recognizes('PK' . "\x03\x04"));
		self::assertFalse(GadgetbridgeReader::recognizes('Time of Measurement,Weight(kg)'));
	}

	public function testGarminCountsFromMidnightSoADayIsItsHighestCount(): void {
		$this->database([
			self::ACTIVITY,
			$this->activity('2026-12-01 08:00', 1200, 62, 90000, 40),
			$this->activity('2026-12-01 18:00', 9500, 110, 710000, 380),
			// Not measured: must not lower anything.
			$this->activity('2026-12-01 19:00', -1, 255, -1, -1),
			// Written at midnight: it is the total of the day that just ended.
			$this->activity('2026-12-02 00:00', 10400, 58, 780000, 410),
			$this->activity('2026-12-02 09:00', 800, 70, 60000, 25),
			$this->activity('2026-12-02 21:00', 4300, 90, 320000, 150),
		]);
		$parsed = (new GadgetbridgeReader())->read($this->path, $this->paris);
		$points = self::byKey($parsed);

		self::assertSame(ImportSource::GADGETBRIDGE, $parsed->source);
		self::assertFalse($parsed->partial);
		self::assertSame(10400.0, $points['day-2026-12-01 ' . MeasureType::STEPS]['value']);
		self::assertSame(7800.0, $points['day-2026-12-01 ' . MeasureType::DISTANCE]['value']);
		self::assertSame(410.0, $points['day-2026-12-01 ' . MeasureType::ACTIVE_CALORIES]['value']);
		self::assertSame(4300.0, $points['day-2026-12-02 ' . MeasureType::STEPS]['value']);
		self::assertSame($this->at('2026-12-01 12:00'), $points['day-2026-12-01 ' . MeasureType::STEPS]['time']);

		// The heart rate read at midnight belongs to the new day.
		self::assertSame(62.0, $points['day-2026-12-01 ' . MeasureType::HEART_RATE_DAY_MIN]['value']);
		self::assertSame(110.0, $points['day-2026-12-01 ' . MeasureType::HEART_RATE_DAY_MAX]['value']);
		self::assertSame(86.0, $points['day-2026-12-01 ' . MeasureType::HEART_RATE_DAY_AVG]['value']);
		self::assertSame(58.0, $points['day-2026-12-02 ' . MeasureType::HEART_RATE_DAY_MIN]['value']);
	}

	public function testDaysFollowTheClockOfTheUserAcrossTheChangeOfHour(): void {
		$this->database([
			self::ACTIVITY,
			// 28 March 2027 is the night the clocks go forward in Paris.
			$this->activity('2027-03-27 23:30', 8000, 60),
			$this->activity('2027-03-28 23:30', 6000, 61),
			$this->activity('2027-03-29 00:30', 100, 62),
		]);
		$points = self::byKey((new GadgetbridgeReader())->read($this->path, $this->paris));
		self::assertSame(8000.0, $points['day-2027-03-27 ' . MeasureType::STEPS]['value']);
		self::assertSame(6000.0, $points['day-2027-03-28 ' . MeasureType::STEPS]['value']);
		self::assertSame(100.0, $points['day-2027-03-29 ' . MeasureType::STEPS]['value']);
		self::assertSame($this->at('2027-03-28 12:00'), $points['day-2027-03-28 ' . MeasureType::STEPS]['time']);
	}

	public function testReadingsOfEveryBrandAreSummedUpPerDay(): void {
		$ms = fn (string $local): int => $this->at($local) * 1000;
		$this->database([
			'CREATE TABLE GARMIN_STRESS_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, STRESS INTEGER NOT NULL)',
			'INSERT INTO GARMIN_STRESS_SAMPLE VALUES (' . $ms('2026-12-01 09:00') . ', 1, 1, 20), (' . $ms('2026-12-01 10:00') . ', 1, 1, 61), (' . $ms('2026-12-01 11:00') . ', 1, 1, -2)',
			'CREATE TABLE HUAMI_STRESS_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, TYPE_NUM INTEGER NOT NULL, STRESS INTEGER NOT NULL)',
			'INSERT INTO HUAMI_STRESS_SAMPLE VALUES (' . $ms('2026-12-01 12:00') . ', 2, 1, 0, 39)',
			'CREATE TABLE GARMIN_BODY_ENERGY_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, ENERGY INTEGER NOT NULL)',
			'INSERT INTO GARMIN_BODY_ENERGY_SAMPLE VALUES (' . $ms('2026-12-01 07:00') . ', 1, 1, 88), (' . $ms('2026-12-01 22:00') . ', 1, 1, 17)',
			'CREATE TABLE GARMIN_HEART_RATE_RESTING_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, HEART_RATE INTEGER NOT NULL)',
			'INSERT INTO GARMIN_HEART_RATE_RESTING_SAMPLE VALUES (' . $ms('2026-12-01 06:30') . ', 1, 1, 51)',
			'CREATE TABLE GARMIN_HRV_SUMMARY_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, WEEKLY_AVERAGE INTEGER, LAST_NIGHT_AVERAGE INTEGER)',
			'INSERT INTO GARMIN_HRV_SUMMARY_SAMPLE VALUES (' . $ms('2026-12-01 06:40') . ', 1, 1, 60, 57), (' . $ms('2026-12-02 06:40') . ', 1, 1, 60, NULL)',
			'CREATE TABLE GARMIN_SLEEP_STATS_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, SLEEP_SCORE INTEGER NOT NULL)',
			'INSERT INTO GARMIN_SLEEP_STATS_SAMPLE VALUES (' . $ms('2026-12-01 06:45') . ', 1, 1, 82)',
			'CREATE TABLE GENERIC_WEIGHT_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, WEIGHT_KG REAL NOT NULL)',
			'INSERT INTO GENERIC_WEIGHT_SAMPLE VALUES (' . $ms('2026-12-01 07:05') . ', 3, 1, 78.42)',
			'CREATE TABLE GENERIC_BLOOD_PRESSURE_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, BP_SYSTOLIC INTEGER NOT NULL, BP_DIASTOLIC INTEGER NOT NULL)',
			'INSERT INTO GENERIC_BLOOD_PRESSURE_SAMPLE VALUES (' . $ms('2026-12-01 07:10') . ', 4, 1, 124, 79)',
			'CREATE TABLE GARMIN_SOLAR_CHARGE_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, PERCENT REAL NOT NULL)',
			'INSERT INTO GARMIN_SOLAR_CHARGE_SAMPLE VALUES (1, 1, 1, 3.5), (2, 1, 1, 4.5)',
		]);
		$parsed = (new GadgetbridgeReader())->read($this->path, $this->paris);
		$points = self::byKey($parsed);
		$day = 'day-2026-12-01 ';

		self::assertSame(40.0, $points[$day . MeasureType::STRESS_AVG]['value']);
		self::assertSame(61.0, $points[$day . MeasureType::STRESS_MAX]['value']);
		self::assertSame(88.0, $points[$day . MeasureType::BODY_BATTERY_HIGH]['value']);
		self::assertSame(17.0, $points[$day . MeasureType::BODY_BATTERY_LOW]['value']);
		self::assertSame(51.0, $points[$day . MeasureType::RESTING_HEART_RATE]['value']);
		self::assertSame($this->at('2026-12-01 06:30'), $points[$day . MeasureType::RESTING_HEART_RATE]['time']);
		self::assertSame(57.0, $points[$day . MeasureType::HEART_RATE_VARIABILITY_SLEEP]['value']);
		self::assertArrayNotHasKey('day-2026-12-02 ' . MeasureType::HEART_RATE_VARIABILITY_SLEEP, $points);
		self::assertSame(82.0, $points[$day . MeasureType::SLEEP_SCORE]['value']);
		$weight = 'weight-' . $this->at('2026-12-01 07:05') . ' ';
		self::assertSame(78.42, $points[$weight . MeasureType::WEIGHT]['value']);
		$pressure = 'bp-' . $this->at('2026-12-01 07:10') . ' ';
		self::assertSame(124.0, $points[$pressure . MeasureType::BP_SYSTOLIC]['value']);
		self::assertSame(79.0, $points[$pressure . MeasureType::BP_DIASTOLIC]['value']);

		// What is not read is named, with its number of lines and nothing else.
		self::assertSame(['GARMIN_SOLAR_CHARGE_SAMPLE' => 2], $parsed->unread);
	}

	public function testANightOfAGarminWatchIsCutIntoItsStages(): void {
		$ms = fn (string $local): int => $this->at($local) * 1000;
		$this->database([
			'CREATE TABLE GARMIN_EVENT_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, EVENT INTEGER NOT NULL, EVENT_TYPE INTEGER, DATA INTEGER)',
			'INSERT INTO GARMIN_EVENT_SAMPLE VALUES (' . $ms('2026-12-01 23:00') . ', 1, 1, 74, 0, 0), (' . $ms('2026-12-02 07:00') . ', 1, 1, 74, 1, 0), '
				// Another kind of event, and a night without stages.
				. '(' . $ms('2026-12-02 03:00') . ', 1, 1, 12, 0, 0), '
				. '(' . $ms('2026-12-02 23:30') . ', 1, 1, 74, 0, 0), (' . $ms('2026-12-03 06:30') . ', 1, 1, 74, 1, 0)',
			'CREATE TABLE GARMIN_SLEEP_STAGE_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, STAGE INTEGER NOT NULL)',
			// Each line closes a stage: light until 00:30, deep until 02:00, REM until 03:00, awake until 03:15, light until 07:00.
			'INSERT INTO GARMIN_SLEEP_STAGE_SAMPLE VALUES (' . $ms('2026-12-02 00:30') . ', 1, 1, 2), (' . $ms('2026-12-02 02:00') . ', 1, 1, 3), '
				. '(' . $ms('2026-12-02 03:00') . ', 1, 1, 4), (' . $ms('2026-12-02 03:15') . ', 1, 1, 1), (' . $ms('2026-12-02 07:00') . ', 1, 1, 2)',
			'CREATE TABLE GARMIN_NAP_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, END_TIMESTAMP INTEGER NOT NULL)',
			'INSERT INTO GARMIN_NAP_SAMPLE VALUES (' . $ms('2026-12-02 13:00') . ', 1, 1, ' . $ms('2026-12-02 13:25') . ')',
		]);
		$points = self::byKey((new GadgetbridgeReader())->read($this->path, $this->paris));
		$wake = $this->at('2026-12-02 07:00');
		$night = 'sleep-' . $wake . ' ';

		self::assertSame(8 * 3600.0, $points[$night . MeasureType::SLEEP_TIME_IN_BED]['value']);
		self::assertSame(5400.0, $points[$night . MeasureType::SLEEP_DEEP_DURATION]['value']);
		self::assertSame(3600.0, $points[$night . MeasureType::SLEEP_REM_DURATION]['value']);
		self::assertSame(900.0, $points[$night . MeasureType::SLEEP_AWAKE_DURATION]['value']);
		self::assertSame(5400.0 + 13500.0, $points[$night . MeasureType::SLEEP_LIGHT_DURATION]['value']);
		self::assertSame(8 * 3600.0 - 900.0, $points[$night . MeasureType::SLEEP_DURATION]['value']);
		self::assertSame($wake, $points[$night . MeasureType::SLEEP_DURATION]['time']);

		$second = 'sleep-' . $this->at('2026-12-03 06:30') . ' ';
		self::assertSame(7 * 3600.0, $points[$second . MeasureType::SLEEP_DURATION]['value']);
		self::assertArrayNotHasKey($second . MeasureType::SLEEP_DEEP_DURATION, $points);

		self::assertSame(1500.0, $points['day-2026-12-02 ' . MeasureType::NAP_DURATION]['value']);
	}

	public function testWorkoutsComeWithTheirFigures(): void {
		$start = $this->at('2026-12-05 10:00');
		$figures = json_encode([
			'activeSeconds' => ['value' => 3000, 'unit' => 'seconds'],
			'distanceMeters' => ['value' => 8.2, 'unit' => 'km'],
			'caloriesBurnt' => ['value' => 640, 'unit' => 'calories_unit'],
			'averageHR' => ['value' => 148, 'unit' => 'bpm'],
			'maxHR' => ['value' => 0, 'unit' => 'bpm'],
			'internalTrack' => ['value' => 'kept out', 'unit' => 'string'],
		]);
		$this->database([
			'CREATE TABLE BASE_ACTIVITY_SUMMARY (_id INTEGER PRIMARY KEY, NAME TEXT, START_TIME INTEGER NOT NULL, END_TIME INTEGER NOT NULL, ACTIVITY_KIND INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, SUMMARY_DATA TEXT)',
			'INSERT INTO BASE_ACTIVITY_SUMMARY VALUES (1, ' . "'Morning loop'" . ', ' . ($start * 1000) . ', ' . (($start + 3300) * 1000) . ', 16, 1, 1, ' . "'" . $figures . "')",
			// A sport that has no name here, without figures.
			'INSERT INTO BASE_ACTIVITY_SUMMARY VALUES (2, NULL, ' . (($start + 86400) * 1000) . ', ' . (($start + 86400 + 600) * 1000) . ', 67109182, 1, 1, NULL)',
		]);
		$parsed = (new GadgetbridgeReader())->read($this->path, $this->paris);
		$points = self::byKey($parsed);

		self::assertCount(2, $parsed->workouts);
		self::assertSame('workout-' . $start, $parsed->workouts[0]->externalId);
		self::assertSame('running', $parsed->workouts[0]->sport);
		self::assertSame('Morning loop', $parsed->workouts[0]->name);
		self::assertSame($start, $parsed->workouts[0]->startedAt);
		self::assertSame('other', $parsed->workouts[1]->sport);
		self::assertNull($parsed->workouts[1]->name);

		$id = 'workout-' . $start . ' ';
		self::assertSame(3000.0, $points[$id . MeasureType::WORKOUT_DURATION]['value']);
		self::assertSame(8200.0, $points[$id . MeasureType::WORKOUT_DISTANCE]['value']);
		self::assertSame(640.0, $points[$id . MeasureType::WORKOUT_CALORIES]['value']);
		self::assertSame(148.0, $points[$id . MeasureType::WORKOUT_HEART_RATE_AVG]['value']);
		self::assertArrayNotHasKey($id . MeasureType::WORKOUT_HEART_RATE_MAX, $points);
		// Without figures, the time between start and end.
		self::assertSame(600.0, $points['workout-' . ($start + 86400) . ' ' . MeasureType::WORKOUT_DURATION]['value']);
	}

	public function testReadingTheSameFileAgainGivesTheSameIds(): void {
		$this->database([self::ACTIVITY, $this->activity('2026-12-01 08:00', 1200, 62), $this->activity('2026-12-01 20:00', 7000, 80)]);
		$first = self::byKey((new GadgetbridgeReader())->read($this->path, $this->paris));
		$second = self::byKey((new GadgetbridgeReader())->read($this->path, $this->paris));
		self::assertSame($first, $second);
	}

	public function testTheFileIsLeftAsItWas(): void {
		$this->database([self::ACTIVITY, $this->activity('2026-12-01 08:00', 1200, 62)]);
		$before = hash_file('sha256', $this->path);
		$folder = scandir(dirname($this->path));
		(new GadgetbridgeReader())->read($this->path, $this->paris);
		self::assertSame($before, hash_file('sha256', $this->path));
		self::assertSame($folder, scandir(dirname($this->path)), 'nothing written next to the file');
	}

	public function testAnotherDatabaseIsNotTakenForGadgetbridge(): void {
		$db = new PDO('sqlite:' . $this->path);
		$db->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
		unset($db);
		$this->expectExceptionMessage(ImportException::UNKNOWN_FORMAT);
		(new GadgetbridgeReader())->read($this->path, $this->paris);
	}

	public function testADatabaseWithoutAnyUsableValueSaysSo(): void {
		$this->database([self::ACTIVITY]);
		$this->expectExceptionMessage(ImportException::EMPTY);
		(new GadgetbridgeReader())->read($this->path, $this->paris);
	}

	public function testADamagedFileIsRefusedWithoutQuotingIt(): void {
		file_put_contents($this->path, "SQLite format 3\x00" . str_repeat('secret value 123 ', 400));
		try {
			(new GadgetbridgeReader())->read($this->path, $this->paris);
			self::fail('A damaged file was read.');
		} catch (ImportException $e) {
			self::assertSame(ImportException::UNREADABLE, $e->getMessage());
		}
	}

	public function testTablesWithStrangeNamesAreLeftAlone(): void {
		$this->database([
			self::ACTIVITY,
			$this->activity('2026-12-01 08:00', 1200, 62),
			'CREATE TABLE "x"" ; DROP TABLE DEVICE; --_STRESS_SAMPLE" (TIMESTAMP INTEGER, STRESS INTEGER)',
			'INSERT INTO "x"" ; DROP TABLE DEVICE; --_STRESS_SAMPLE" VALUES (1764579600000, 50)',
		]);
		$parsed = (new GadgetbridgeReader())->read($this->path, $this->paris);
		self::assertArrayNotHasKey('day-2026-12-01 ' . MeasureType::STRESS_AVG, self::byKey($parsed));
		self::assertSame([], $parsed->unread);
	}
}
