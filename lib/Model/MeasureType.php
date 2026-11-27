<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

/**
 * Provider-independent vocabulary. Every provider translates its own codes
 * into these types, so that tools reading the API never depend on a brand.
 *
 * Units follow UCUM (https://ucum.org), the unit code system used by FHIR.
 */
final class MeasureType {
	public const WEIGHT = 'weight';
	public const HEIGHT = 'height';
	public const FAT_FREE_MASS = 'fat_free_mass';
	public const FAT_RATIO = 'fat_ratio';
	public const FAT_MASS = 'fat_mass';
	public const MUSCLE_MASS = 'muscle_mass';
	public const BONE_MASS = 'bone_mass';
	public const HYDRATION = 'hydration';
	public const BP_SYSTOLIC = 'bp_systolic';
	public const BP_DIASTOLIC = 'bp_diastolic';
	public const HEART_RATE = 'heart_rate';
	public const SPO2 = 'spo2';
	public const TEMPERATURE = 'temperature';
	public const BODY_TEMPERATURE = 'body_temperature';
	public const SKIN_TEMPERATURE = 'skin_temperature';
	public const PULSE_WAVE_VELOCITY = 'pulse_wave_velocity';
	public const VO2_MAX = 'vo2_max';
	public const VASCULAR_AGE = 'vascular_age';

	// Daily totals. One value per calendar day, stamped at noon local time.
	public const STEPS = 'steps';
	public const DISTANCE = 'distance';
	public const FLOORS_CLIMBED = 'floors_climbed';
	public const ACTIVE_CALORIES = 'active_calories';
	public const TOTAL_CALORIES = 'total_calories';
	public const ACTIVITY_LIGHT_DURATION = 'activity_light_duration';
	public const ACTIVITY_MODERATE_DURATION = 'activity_moderate_duration';
	public const ACTIVITY_INTENSE_DURATION = 'activity_intense_duration';
	public const HEART_RATE_DAY_AVG = 'heart_rate_day_avg';
	public const HEART_RATE_DAY_MIN = 'heart_rate_day_min';
	public const HEART_RATE_DAY_MAX = 'heart_rate_day_max';
	public const RESTING_HEART_RATE = 'resting_heart_rate';

	// Sleep. One value per sleep period, stamped at its end (wake-up time).
	public const SLEEP_DURATION = 'sleep_duration';
	public const SLEEP_TIME_IN_BED = 'sleep_time_in_bed';
	public const SLEEP_LIGHT_DURATION = 'sleep_light_duration';
	public const SLEEP_DEEP_DURATION = 'sleep_deep_duration';
	public const SLEEP_REM_DURATION = 'sleep_rem_duration';
	public const SLEEP_AWAKE_DURATION = 'sleep_awake_duration';
	public const SLEEP_LATENCY = 'sleep_latency';
	public const SLEEP_WAKEUPS = 'sleep_wakeups';
	public const SLEEP_SCORE = 'sleep_score';
	public const SNORING_DURATION = 'snoring_duration';
	public const HEART_RATE_SLEEP_AVG = 'heart_rate_sleep_avg';
	public const HEART_RATE_SLEEP_MIN = 'heart_rate_sleep_min';
	public const HEART_RATE_SLEEP_MAX = 'heart_rate_sleep_max';
	public const RESPIRATORY_RATE_SLEEP_AVG = 'respiratory_rate_sleep_avg';

	/** @var array<string, string> type => UCUM unit */
	public const UNITS = [
		self::WEIGHT => 'kg',
		self::HEIGHT => 'm',
		self::FAT_FREE_MASS => 'kg',
		self::FAT_RATIO => '%',
		self::FAT_MASS => 'kg',
		self::MUSCLE_MASS => 'kg',
		self::BONE_MASS => 'kg',
		self::HYDRATION => 'kg',
		self::BP_SYSTOLIC => 'mm[Hg]',
		self::BP_DIASTOLIC => 'mm[Hg]',
		self::HEART_RATE => '/min',
		self::SPO2 => '%',
		self::TEMPERATURE => 'Cel',
		self::BODY_TEMPERATURE => 'Cel',
		self::SKIN_TEMPERATURE => 'Cel',
		self::PULSE_WAVE_VELOCITY => 'm/s',
		self::VO2_MAX => 'mL/min/kg',
		self::VASCULAR_AGE => 'a',
		self::STEPS => '{steps}',
		self::DISTANCE => 'm',
		self::FLOORS_CLIMBED => '{floors}',
		self::ACTIVE_CALORIES => 'kcal',
		self::TOTAL_CALORIES => 'kcal',
		self::ACTIVITY_LIGHT_DURATION => 's',
		self::ACTIVITY_MODERATE_DURATION => 's',
		self::ACTIVITY_INTENSE_DURATION => 's',
		self::HEART_RATE_DAY_AVG => '/min',
		self::HEART_RATE_DAY_MIN => '/min',
		self::HEART_RATE_DAY_MAX => '/min',
		self::RESTING_HEART_RATE => '/min',
		self::SLEEP_DURATION => 's',
		self::SLEEP_TIME_IN_BED => 's',
		self::SLEEP_LIGHT_DURATION => 's',
		self::SLEEP_DEEP_DURATION => 's',
		self::SLEEP_REM_DURATION => 's',
		self::SLEEP_AWAKE_DURATION => 's',
		self::SLEEP_LATENCY => 's',
		self::SLEEP_WAKEUPS => '{count}',
		self::SLEEP_SCORE => '{score}',
		self::SNORING_DURATION => 's',
		self::HEART_RATE_SLEEP_AVG => '/min',
		self::HEART_RATE_SLEEP_MIN => '/min',
		self::HEART_RATE_SLEEP_MAX => '/min',
		self::RESPIRATORY_RATE_SLEEP_AVG => '/min',
	];

	/** @var array<string, string> type => English label, translated in the templates */
	public const LABELS = [
		self::WEIGHT => 'Weight',
		self::HEIGHT => 'Height',
		self::FAT_FREE_MASS => 'Fat-free mass',
		self::FAT_RATIO => 'Body fat percentage',
		self::FAT_MASS => 'Fat mass',
		self::MUSCLE_MASS => 'Muscle mass',
		self::BONE_MASS => 'Bone mass',
		self::HYDRATION => 'Body water',
		self::BP_SYSTOLIC => 'Systolic blood pressure',
		self::BP_DIASTOLIC => 'Diastolic blood pressure',
		self::HEART_RATE => 'Heart rate',
		self::SPO2 => 'Blood oxygen (SpO2)',
		self::TEMPERATURE => 'Temperature',
		self::BODY_TEMPERATURE => 'Body temperature',
		self::SKIN_TEMPERATURE => 'Skin temperature',
		self::PULSE_WAVE_VELOCITY => 'Pulse wave velocity',
		self::VO2_MAX => 'VO2 max',
		self::VASCULAR_AGE => 'Vascular age',
		self::STEPS => 'Steps (per day)',
		self::DISTANCE => 'Distance (per day)',
		self::FLOORS_CLIMBED => 'Floors climbed (per day)',
		self::ACTIVE_CALORIES => 'Active calories (per day)',
		self::TOTAL_CALORIES => 'Total calories (per day)',
		self::ACTIVITY_LIGHT_DURATION => 'Light activity (per day)',
		self::ACTIVITY_MODERATE_DURATION => 'Moderate activity (per day)',
		self::ACTIVITY_INTENSE_DURATION => 'Intense activity (per day)',
		self::HEART_RATE_DAY_AVG => 'Average heart rate (day)',
		self::HEART_RATE_DAY_MIN => 'Lowest heart rate (day)',
		self::HEART_RATE_DAY_MAX => 'Highest heart rate (day)',
		self::RESTING_HEART_RATE => 'Resting heart rate',
		self::SLEEP_DURATION => 'Sleep duration',
		self::SLEEP_TIME_IN_BED => 'Time in bed',
		self::SLEEP_LIGHT_DURATION => 'Light sleep',
		self::SLEEP_DEEP_DURATION => 'Deep sleep',
		self::SLEEP_REM_DURATION => 'REM sleep',
		self::SLEEP_AWAKE_DURATION => 'Time awake during sleep',
		self::SLEEP_LATENCY => 'Time to fall asleep',
		self::SLEEP_WAKEUPS => 'Wake-ups',
		self::SLEEP_SCORE => 'Sleep score',
		self::SNORING_DURATION => 'Snoring',
		self::HEART_RATE_SLEEP_AVG => 'Average heart rate (sleep)',
		self::HEART_RATE_SLEEP_MIN => 'Lowest heart rate (sleep)',
		self::HEART_RATE_SLEEP_MAX => 'Highest heart rate (sleep)',
		self::RESPIRATORY_RATE_SLEEP_AVG => 'Respiratory rate (sleep)',
	];

	/**
	 * How the types are grouped on the charts page, in display order.
	 *
	 * @var array<string, list<string>> section => types
	 */
	public const SECTIONS = [
		'body' => [
			self::WEIGHT, self::FAT_RATIO, self::FAT_MASS, self::FAT_FREE_MASS, self::MUSCLE_MASS,
			self::BONE_MASS, self::HYDRATION, self::HEIGHT, self::TEMPERATURE, self::BODY_TEMPERATURE,
			self::SKIN_TEMPERATURE,
		],
		'heart' => [
			self::BP_SYSTOLIC, self::BP_DIASTOLIC, self::RESTING_HEART_RATE, self::HEART_RATE,
			self::HEART_RATE_DAY_AVG, self::HEART_RATE_DAY_MIN, self::HEART_RATE_DAY_MAX, self::SPO2,
			self::PULSE_WAVE_VELOCITY, self::VASCULAR_AGE, self::VO2_MAX,
		],
		'activity' => [
			self::STEPS, self::DISTANCE, self::FLOORS_CLIMBED, self::ACTIVE_CALORIES, self::TOTAL_CALORIES,
			self::ACTIVITY_LIGHT_DURATION, self::ACTIVITY_MODERATE_DURATION, self::ACTIVITY_INTENSE_DURATION,
		],
		'sleep' => [
			self::SLEEP_DURATION, self::SLEEP_SCORE, self::SLEEP_TIME_IN_BED, self::SLEEP_DEEP_DURATION,
			self::SLEEP_LIGHT_DURATION, self::SLEEP_REM_DURATION, self::SLEEP_AWAKE_DURATION, self::SLEEP_LATENCY,
			self::SLEEP_WAKEUPS, self::SNORING_DURATION, self::HEART_RATE_SLEEP_AVG, self::HEART_RATE_SLEEP_MIN,
			self::HEART_RATE_SLEEP_MAX, self::RESPIRATORY_RATE_SLEEP_AVG,
		],
	];

	/** @var array<string, string> section => English title, translated by the caller */
	public const SECTION_TITLES = [
		'body' => 'Body',
		'heart' => 'Heart',
		'activity' => 'Activity',
		'sleep' => 'Sleep',
	];

	/**
	 * Totals of a day or of a night. On a chart they are columns, and over a
	 * long period they are averaged per week or per month. The other types
	 * are readings and are drawn as a line.
	 */
	public const TOTALS = [
		self::STEPS, self::DISTANCE, self::FLOORS_CLIMBED, self::ACTIVE_CALORIES, self::TOTAL_CALORIES,
		self::ACTIVITY_LIGHT_DURATION, self::ACTIVITY_MODERATE_DURATION, self::ACTIVITY_INTENSE_DURATION,
		self::SLEEP_DURATION, self::SLEEP_TIME_IN_BED, self::SLEEP_DEEP_DURATION, self::SLEEP_LIGHT_DURATION,
		self::SLEEP_REM_DURATION, self::SLEEP_AWAKE_DURATION, self::SLEEP_WAKEUPS, self::SNORING_DURATION,
	];

	/**
	 * Units as people write them. The API and the exports keep UCUM codes.
	 * A unit that is not listed is shown as is ("kg", "%", "m/s").
	 *
	 * @var array<string, string> UCUM unit => English display unit
	 */
	public const DISPLAY_UNITS = [
		'mm[Hg]' => 'mmHg',
		'/min' => 'bpm',
		'Cel' => '°C',
		'a' => 'years',
		'{steps}' => 'steps',
		'{floors}' => 'floors',
		'{count}' => '',
		'{score}' => '',
	];

	/** @var array<string, string> type => English display unit, when the unit alone is ambiguous */
	private const DISPLAY_UNITS_BY_TYPE = [
		self::RESPIRATORY_RATE_SLEEP_AVG => 'breaths/min',
	];

	/**
	 * The only display units that may go through the translator. Anything
	 * else must not: the translator reads "%" as a placeholder.
	 */
	public const TRANSLATED_UNITS = ['years', 'steps', 'floors', 'breaths/min'];

	public static function isKnown(string $type): bool {
		return isset(self::UNITS[$type]);
	}

	/** English label of a type; an unknown type is returned as is. */
	public static function label(string $type): string {
		return self::LABELS[$type] ?? $type;
	}

	/** English display unit of a type, possibly empty (a score has no unit). */
	public static function displayUnit(string $type, string $unit): string {
		return self::DISPLAY_UNITS_BY_TYPE[$type] ?? self::DISPLAY_UNITS[$unit] ?? $unit;
	}

	/**
	 * Durations are stored in seconds and shown in hours and minutes.
	 *
	 * @return array{0: int, 1: int} hours, minutes
	 */
	public static function hoursAndMinutes(float $seconds): array {
		$minutes = (int)round($seconds / 60);
		return [intdiv($minutes, 60), $minutes % 60];
	}

	/** Position of a type in the vocabulary, to list related types together. */
	public static function rank(string $type): int {
		$rank = array_search($type, array_keys(self::UNITS), true);
		return $rank === false ? PHP_INT_MAX : $rank;
	}

	/** At most two decimals, written the way the given locale writes numbers. */
	public static function formatValue(float $value, string $locale): string {
		if (class_exists(\NumberFormatter::class)) {
			$formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
			$formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
			$formatted = $formatter->format($value);
			if (is_string($formatted)) {
				return $formatted;
			}
		}
		$plain = number_format($value, 2, '.', '');
		return str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain;
	}
}
