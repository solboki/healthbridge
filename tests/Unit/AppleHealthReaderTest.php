<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Import\AppleHealthReader;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Import\ParsedFile;
use OCA\HealthBridge\Model\MeasureType;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class AppleHealthReaderTest extends TestCase {
	/** @var list<string> */
	private array $files = [];

	protected function tearDown(): void {
		array_map('unlink', array_filter($this->files, 'is_file'));
	}

	private function file(string $content, string $suffix = '.xml'): string {
		$path = tempnam(sys_get_temp_dir(), 'hb') . $suffix;
		file_put_contents($path, $content);
		return $this->files[] = $path;
	}

	private static function export(string $body): string {
		return <<<XML
			<?xml version="1.0" encoding="UTF-8"?>
			<!DOCTYPE HealthData [
			<!ELEMENT HealthData (ExportDate,Me,(Record|Correlation|Workout|ActivitySummary)*)>
			<!ATTLIST HealthData locale CDATA #REQUIRED>
			]>
			<HealthData locale="fr_FR">
			 <ExportDate value="2026-11-28 12:00:00 +0100"/>
			 <Me HKCharacteristicTypeIdentifierDateOfBirth="1980-01-01"/>
			$body
			</HealthData>
			XML;
	}

	private static function record(string $type, string $source, string $unit, string $start, string $value, ?string $end = null): string {
		return sprintf(
			' <Record type="%s" sourceName="%s" unit="%s" creationDate="%s" startDate="%s" endDate="%s" value="%s"><MetadataEntry key="k" value="v"/></Record>' . "\n",
			$type, $source, $unit, $start, $start, $end ?? $start, $value,
		);
	}

	/**
	 * @return array<string, array<string, array{0: float, 1: int}>> type => external id => value, time
	 */
	private static function index(ParsedFile $file): array {
		$index = [];
		foreach ($file->points as $point) {
			self::assertSame(MeasureType::UNITS[$point->type], $point->unit);
			self::assertArrayNotHasKey($point->externalId, $index[$point->type] ?? [], 'Same measure twice');
			$index[$point->type][$point->externalId] = [$point->value, $point->measuredAt];
		}
		return $index;
	}

	public function testReadingsAreKeptAndConverted(): void {
		$q = 'HKQuantityTypeIdentifier';
		$xml = self::export(
			self::record($q . 'BodyMass', 'Renpho', 'kg', '2024-01-15 07:32:10 +0100', '75.2')
			. self::record($q . 'BodyMass', 'Balance', 'lb', '2024-01-16 07:00:00 +0100', '165')
			. self::record($q . 'BodyFatPercentage', 'Renpho', '%', '2024-01-15 07:32:10 +0100', '0.213')
			. self::record($q . 'Height', 'Santé', 'cm', '2020-05-01 10:00:00 +0200', '180')
			. self::record($q . 'BodyTemperature', 'Thermo', 'degF', '2024-01-15 08:00:00 +0100', '98.6')
			. self::record($q . 'BloodGlucose', 'Lecteur', 'mg/dL', '2024-01-15 09:00:00 +0100', '90')
			// A blood pressure reading is a group of two records.
			. ' <Correlation type="HKCorrelationTypeIdentifierBloodPressure" sourceName="Tensio" startDate="2024-01-15 09:30:00 +0100" endDate="2024-01-15 09:30:00 +0100">' . "\n"
			. self::record($q . 'BloodPressureSystolic', 'Tensio', 'mmHg', '2024-01-15 09:30:00 +0100', '121')
			. self::record($q . 'BloodPressureDiastolic', 'Tensio', 'mmHg', '2024-01-15 09:30:00 +0100', '79')
			. " </Correlation>\n"
			. self::record($q . 'BloodPressureSystolic', 'Tensio', 'mmHg', '2024-01-15 09:30:00 +0100', '121')
			. self::record($q . 'DietaryCaffeine', 'App', 'mg', '2024-01-15 09:30:00 +0100', '80')
			. self::record($q . 'BodyMass', 'Balance', 'stone-ish', '2024-01-17 07:00:00 +0100', '12'),
		);
		$parsed = (new AppleHealthReader())->read($this->file($xml));
		$index = self::index($parsed);

		self::assertSame('apple_health', $parsed->source);
		self::assertFalse($parsed->partial);
		$morning = gmmktime(6, 32, 10, 1, 15, 2024);
		self::assertSame([75.2, $morning], $index['weight']['r:' . $morning]);
		self::assertSame(74.84, array_values($index['weight'])[1][0]);
		self::assertCount(2, $index['weight'], 'An unknown unit is left out');
		self::assertSame(21.3, $index['fat_ratio']['r:' . $morning][0]);
		self::assertSame(1.8, array_values($index['height'])[0][0]);
		self::assertSame(37.0, array_values($index['body_temperature'])[0][0]);
		self::assertSame(5.0, array_values($index['blood_glucose'])[0][0]);
		self::assertSame(121.0, array_values($index['bp_systolic'])[0][0]);
		self::assertSame(79.0, array_values($index['bp_diastolic'])[0][0]);
		self::assertSame(['HKQuantityTypeIdentifierDietaryCaffeine' => 1], $parsed->unread);
	}

	public function testDaysAreTotalledWithoutCountingAWalkTwice(): void {
		$q = 'HKQuantityTypeIdentifier';
		$xml = self::export(
			self::record($q . 'StepCount', 'iPhone', 'count', '2024-01-15 08:00:00 +0100', '1000')
			. self::record($q . 'StepCount', 'iPhone', 'count', '2024-01-15 18:00:00 +0100', '2000')
			. self::record($q . 'StepCount', 'Montre', 'count', '2024-01-15 08:00:00 +0100', '1100')
			. self::record($q . 'StepCount', 'Montre', 'count', '2024-01-15 18:00:00 +0100', '2500')
			. self::record($q . 'StepCount', 'iPhone', 'count', '2024-01-16 00:30:00 +0100', '50')
			. self::record($q . 'DistanceWalkingRunning', 'iPhone', 'km', '2024-01-15 08:00:00 +0100', '2.5')
			. self::record($q . 'DistanceWalkingRunning', 'iPhone', 'mi', '2024-01-16 08:00:00 +0100', '1')
			. self::record($q . 'ActiveEnergyBurned', 'Montre', 'kJ', '2024-01-16 08:00:00 +0100', '418.4')
			. self::record($q . 'ActiveEnergyBurned', 'Montre', 'kcal', '2024-01-15 08:00:00 +0100', '300')
			. self::record($q . 'AppleExerciseTime', 'Montre', 'min', '2024-01-16 08:00:00 +0100', '1')
			. self::record($q . 'HeartRate', 'Montre', 'count/min', '2024-01-15 08:00:00 +0100', '50')
			. self::record($q . 'HeartRate', 'Montre', 'count/min', '2024-01-15 09:00:00 +0100', '61')
			. self::record($q . 'HeartRate', 'Montre', 'count/min', '2024-01-15 10:00:00 +0100', '150')
			. self::record($q . 'OxygenSaturation', 'Montre', '%', '2024-01-15 03:00:00 +0100', '0.97')
			. self::record($q . 'OxygenSaturation', 'Montre', '%', '2024-01-15 04:00:00 +0100', '0.93')
			. self::record($q . 'HeartRateVariabilitySDNN', 'Montre', 'ms', '2024-01-15 04:00:00 +0100', '42.5')
			// Apple totals the active energy itself: that total wins.
			. ' <ActivitySummary dateComponents="2024-01-15" activeEnergyBurned="512.3" activeEnergyBurnedUnit="kcal" appleExerciseTime="35" appleStandHours="12"/>' . "\n"
			. ' <ActivitySummary dateComponents="2024-01-16" activeEnergyBurned="0" activeEnergyBurnedUnit="kcal" appleExerciseTime="0" appleStandHours="0"/>' . "\n",
		);
		$index = self::index((new AppleHealthReader())->read($this->file($xml)));

		$noon = gmmktime(11, 0, 0, 1, 15, 2024);
		self::assertSame([3600.0, $noon], $index['steps']['day:2024-01-15']);
		self::assertSame(50.0, $index['steps']['day:2024-01-16'][0]);
		self::assertSame(2500.0, $index['distance']['day:2024-01-15'][0]);
		self::assertSame(1609.34, $index['distance']['day:2024-01-16'][0]);
		self::assertSame(512.3, $index['active_calories']['day:2024-01-15'][0]);
		self::assertSame(100.0, $index['active_calories']['day:2024-01-16'][0]);
		self::assertSame(2100.0, $index['activity_moderate_duration']['day:2024-01-15'][0]);
		self::assertSame(60.0, $index['activity_moderate_duration']['day:2024-01-16'][0]);
		self::assertSame(87.0, $index['heart_rate_day_avg']['day:2024-01-15'][0]);
		self::assertSame(50.0, $index['heart_rate_day_min']['day:2024-01-15'][0]);
		self::assertSame(150.0, $index['heart_rate_day_max']['day:2024-01-15'][0]);
		self::assertSame(95.0, $index['spo2_day_avg']['day:2024-01-15'][0]);
		self::assertSame(93.0, $index['spo2_day_min']['day:2024-01-15'][0]);
		self::assertSame(42.5, $index['heart_rate_variability']['day:2024-01-15'][0]);
	}

	public function testANightIsDatedAtWakeUpAndReadFromOneSource(): void {
		$sleep = 'HKCategoryTypeIdentifierSleepAnalysis';
		$v = 'HKCategoryValueSleepAnalysis';
		$xml = self::export(
			self::record($sleep, 'Montre', '', '2024-01-14 23:00:00 +0100', $v . 'AsleepCore', '2024-01-15 01:00:00 +0100')
			. self::record($sleep, 'Montre', '', '2024-01-15 01:00:00 +0100', $v . 'AsleepDeep', '2024-01-15 02:00:00 +0100')
			. self::record($sleep, 'Montre', '', '2024-01-15 02:00:00 +0100', $v . 'Awake', '2024-01-15 02:10:00 +0100')
			. self::record($sleep, 'Montre', '', '2024-01-15 02:10:00 +0100', $v . 'AsleepREM', '2024-01-15 03:10:00 +0100')
			. self::record($sleep, 'Montre', '', '2024-01-15 03:10:00 +0100', $v . 'AsleepCore', '2024-01-15 06:40:00 +0100')
			// The phone only knows the time in bed, and another app saw less sleep.
			. self::record($sleep, 'iPhone', '', '2024-01-14 22:45:00 +0100', $v . 'InBed', '2024-01-15 06:45:00 +0100')
			. self::record($sleep, 'AutreApp', '', '2024-01-15 00:00:00 +0100', $v . 'AsleepUnspecified', '2024-01-15 05:00:00 +0100')
			// An older night, from a phone alone.
			. self::record($sleep, 'iPhone', '', '2019-03-01 23:30:00 +0100', $v . 'InBed', '2019-03-02 07:00:00 +0100')
			. self::record($sleep, 'iPhone', '', '2019-03-01 23:50:00 +0100', 'HKCategoryValueSleepAnalysisAsleep', '2019-03-02 06:50:00 +0100'),
		);
		$index = self::index((new AppleHealthReader())->read($this->file($xml)));

		$wake = gmmktime(5, 40, 0, 1, 15, 2024);
		self::assertSame([7.5 * 3600, $wake], $index['sleep_duration']['sleep:2024-01-15']);
		self::assertSame(5.5 * 3600, $index['sleep_light_duration']['sleep:2024-01-15'][0]);
		self::assertSame(3600.0, $index['sleep_deep_duration']['sleep:2024-01-15'][0]);
		self::assertSame(3600.0, $index['sleep_rem_duration']['sleep:2024-01-15'][0]);
		self::assertSame(600.0, $index['sleep_awake_duration']['sleep:2024-01-15'][0]);
		self::assertSame(8.0 * 3600, $index['sleep_time_in_bed']['sleep:2024-01-15'][0]);
		self::assertSame(7.0 * 3600, $index['sleep_duration']['sleep:2019-03-02'][0]);
		self::assertArrayNotHasKey('sleep:2019-03-02', $index['sleep_deep_duration']);
	}

	public function testWorkoutsKeepTheirSportAndFigures(): void {
		$xml = self::export(
			' <Workout workoutActivityType="HKWorkoutActivityTypeRunning" duration="30.5" durationUnit="min" totalDistance="5.2" totalDistanceUnit="km" totalEnergyBurned="410" totalEnergyBurnedUnit="kcal" sourceName="Montre" startDate="2024-01-15 18:00:00 +0100" endDate="2024-01-15 18:30:30 +0100"/>' . "\n"
			. ' <Workout workoutActivityType="HKWorkoutActivityTypeTraditionalStrengthTraining" duration="45" durationUnit="min" sourceName="Montre" startDate="2024-01-16 18:00:00 +0100" endDate="2024-01-16 18:45:00 +0100">' . "\n"
			. '  <MetadataEntry key="HKIndoorWorkout" value="1"/>' . "\n"
			. '  <WorkoutStatistics type="HKQuantityTypeIdentifierActiveEnergyBurned" startDate="x" endDate="y" sum="250.4" unit="kcal"/>' . "\n"
			. '  <WorkoutStatistics type="HKQuantityTypeIdentifierHeartRate" startDate="x" endDate="y" average="118.6" minimum="80" maximum="151" unit="count/min"/>' . "\n"
			. " </Workout>\n"
			. ' <Workout workoutActivityType="HKWorkoutActivityTypeWaterPolo" duration="20" durationUnit="min" sourceName="Montre" startDate="2024-01-17 18:00:00 +0100" endDate="2024-01-17 18:20:00 +0100"/>' . "\n"
			. ' <Workout workoutActivityType="HKWorkoutActivityTypeRunning" duration="60" durationUnit="min" sourceName="Connect" startDate="2024-01-18 18:00:00 +0100" endDate="2024-01-18 19:00:00 +0100"/>' . "\n",
		);
		$parsed = (new AppleHealthReader())->read($this->file($xml));
		$index = self::index($parsed);

		$run = 'workout:' . gmmktime(17, 0, 0, 1, 15, 2024);
		$gym = 'workout:' . gmmktime(17, 0, 0, 1, 16, 2024);
		self::assertSame(['running', 'strength_training', 'water_polo'], array_map(static fn ($w) => $w->sport, $parsed->workouts));
		self::assertSame($run, $parsed->workouts[0]->externalId);
		self::assertNull($parsed->workouts[0]->name);
		self::assertSame(1830.0, $index['workout_duration'][$run][0]);
		self::assertSame(5200.0, $index['workout_distance'][$run][0]);
		self::assertSame(410.0, $index['workout_calories'][$run][0]);
		self::assertSame(250.4, $index['workout_calories'][$gym][0]);
		self::assertSame(119.0, $index['workout_heart_rate_avg'][$gym][0]);
		self::assertSame(151.0, $index['workout_heart_rate_max'][$gym][0]);
		self::assertCount(3, $index['workout_duration'], 'The workout Garmin wrote is left out');
	}

	public function testWhatWithingsAndGarminWroteIsLeftOutUnlessAsked(): void {
		$q = 'HKQuantityTypeIdentifier';
		$xml = self::export(
			self::record($q . 'BodyMass', 'Withings', 'kg', '2024-01-15 07:00:00 +0100', '75')
			. self::record($q . 'BodyMass', 'Health Mate', 'kg', '2024-01-16 07:00:00 +0100', '75')
			. self::record($q . 'StepCount', 'Connect', 'count', '2024-01-15 08:00:00 +0100', '9000')
			. self::record($q . 'StepCount', 'Garmin Connect', 'count', '2024-01-16 08:00:00 +0100', '9000')
			. self::record($q . 'StepCount', 'iPhone', 'count', '2024-01-15 08:00:00 +0100', '4000'),
		);
		$path = $this->file($xml);
		$index = self::index((new AppleHealthReader())->read($path, true));
		self::assertArrayNotHasKey('weight', $index);
		self::assertSame(['day:2024-01-15' => 4000.0], array_map(static fn (array $p): float => $p[0], $index['steps']));

		$index = self::index((new AppleHealthReader())->read($path, false));
		self::assertCount(2, $index['weight']);
		self::assertSame(9000.0, $index['steps']['day:2024-01-15'][0]);
	}

	public function testTheArchiveIsReadWhateverTheLanguageOfThePhone(): void {
		$q = 'HKQuantityTypeIdentifier';
		$path = $this->file('', '.zip');
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
		$zip->addFromString('apple_health_export/export_cda.xml', '<ClinicalDocument>' . str_repeat('x', 5000) . '</ClinicalDocument>');
		$zip->addFromString('apple_health_export/exportation.xml', self::export(self::record($q . 'BodyMass', 'Balance', 'kg', '2024-01-15 07:00:00 +0100', '75')));
		$zip->addFromString('apple_health_export/workout-routes/route.gpx', '<gpx/>');
		$zip->close();

		$parsed = (new AppleHealthReader())->read($path);
		self::assertCount(1, $parsed->points);
		self::assertTrue(AppleHealthReader::recognizes((string)file_get_contents($path, false, null, 0, 100)));
	}

	public function testADamagedFileGivesWhatCouldBeRead(): void {
		$q = 'HKQuantityTypeIdentifier';
		$whole = self::export(str_repeat(self::record($q . 'BodyMass', 'Balance', 'kg', '2024-01-15 07:00:00 +0100', '75'), 400));
		$parsed = (new AppleHealthReader())->read($this->file(substr($whole, 0, (int)(strlen($whole) / 2))));
		self::assertTrue($parsed->partial);
		self::assertCount(1, $parsed->points);
	}

	/**
	 * @dataProvider refusedFiles
	 */
	public function testOtherFilesAreRefused(string $content, string $suffix, string $reason): void {
		try {
			(new AppleHealthReader())->read($this->file($content, $suffix));
			self::fail('Accepted');
		} catch (ImportException $e) {
			self::assertSame($reason, $e->getMessage());
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function refusedFiles(): array {
		$bomb = '<?xml version="1.0"?><!DOCTYPE HealthData [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;">]>'
			. '<HealthData><Record type="HKQuantityTypeIdentifierBodyMass" sourceName="&b;" unit="kg" startDate="2024-01-15 07:00:00 +0100" endDate="x" value="&b;"/></HealthData>';
		return [
			'another XML file' => ['<?xml version="1.0"?><gpx><Record type="x"/></gpx>', '.xml', ImportException::UNKNOWN_FORMAT],
			'an export without anything we read' => [self::export(' <Record type="HKQuantityTypeIdentifierDietaryCaffeine" sourceName="a" unit="mg" startDate="2024-01-15 07:00:00 +0100" endDate="x" value="1"/>'), '.xml', ImportException::EMPTY],
			'not XML at all' => ['hello', '.xml', ImportException::UNREADABLE],
			'a broken archive' => ["PK\x03\x04broken", '.zip', ImportException::UNREADABLE],
			'entities are not expanded into values' => [$bomb, '.xml', ImportException::EMPTY],
		];
	}

	public function testDatesAndUnits(): void {
		self::assertSame([gmmktime(6, 32, 10, 1, 15, 2024), 3600, '2024-01-15'], AppleHealthReader::time('2024-01-15 07:32:10 +0100'));
		self::assertSame([gmmktime(4, 30, 0, 1, 16, 2024), -18000, '2024-01-15'], AppleHealthReader::time('2024-01-15 23:30:00 -0500'));
		self::assertNull(AppleHealthReader::time('2024-01-15T07:32:10Z'));
		self::assertNull(AppleHealthReader::time(''));
		self::assertNull(AppleHealthReader::convert('mass', 1.0, 'parsec'));
		self::assertSame(1000.0, AppleHealthReader::convert('volume', 1.0, 'L'));
	}
}
