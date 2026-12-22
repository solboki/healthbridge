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

	// Stress, energy reserve, fitness and workouts. Scores are those of the
	// provider (0 to 100 for stress and for the energy reserve). A workout is
	// one value per session, stamped at its start.
	public const HEART_RATE_VARIABILITY_SLEEP = 'heart_rate_variability_sleep';
	public const SPO2_DAY_AVG = 'spo2_day_avg';
	public const SPO2_DAY_MIN = 'spo2_day_min';
	public const RESPIRATORY_RATE_DAY_AVG = 'respiratory_rate_day_avg';
	public const FLOORS_DESCENDED = 'floors_descended';
	public const RESTING_CALORIES = 'resting_calories';
	public const SEDENTARY_DURATION = 'sedentary_duration';
	public const ACTIVE_DURATION = 'active_duration';
	public const HIGHLY_ACTIVE_DURATION = 'highly_active_duration';
	public const WATER_INTAKE = 'water_intake';
	public const STRESS_AVG = 'stress_avg';
	public const STRESS_MAX = 'stress_max';
	public const STRESS_REST_DURATION = 'stress_rest_duration';
	public const STRESS_LOW_DURATION = 'stress_low_duration';
	public const STRESS_MEDIUM_DURATION = 'stress_medium_duration';
	public const STRESS_HIGH_DURATION = 'stress_high_duration';
	public const BODY_BATTERY_HIGH = 'body_battery_high';
	public const BODY_BATTERY_LOW = 'body_battery_low';
	public const BODY_BATTERY_CHARGED = 'body_battery_charged';
	public const BODY_BATTERY_DRAINED = 'body_battery_drained';
	public const BODY_BATTERY_SLEEP_GAIN = 'body_battery_sleep_gain';
	public const STRESS_SLEEP_AVG = 'stress_sleep_avg';
	public const SPO2_SLEEP_AVG = 'spo2_sleep_avg';
	public const SPO2_SLEEP_MIN = 'spo2_sleep_min';
	public const RESPIRATORY_RATE_SLEEP_MIN = 'respiratory_rate_sleep_min';
	public const RESPIRATORY_RATE_SLEEP_MAX = 'respiratory_rate_sleep_max';
	public const NAP_DURATION = 'nap_duration';
	public const FITNESS_AGE = 'fitness_age';
	public const TRAINING_READINESS = 'training_readiness';
	public const WORKOUT_DURATION = 'workout_duration';
	public const WORKOUT_DISTANCE = 'workout_distance';
	public const WORKOUT_CALORIES = 'workout_calories';
	public const WORKOUT_ELEVATION_GAIN = 'workout_elevation_gain';
	public const WORKOUT_HEART_RATE_AVG = 'workout_heart_rate_avg';
	public const WORKOUT_HEART_RATE_MAX = 'workout_heart_rate_max';
	public const WORKOUT_TRAINING_LOAD = 'workout_training_load';

	// Added with the import of files.
	public const BMI = 'bmi';
	public const BLOOD_GLUCOSE = 'blood_glucose';
	public const HEART_RATE_VARIABILITY = 'heart_rate_variability';

	// Body measurements taken with a tape measure. One value per reading.
	public const GIRTH_NECK = 'girth_neck';
	public const GIRTH_SHOULDER = 'girth_shoulder';
	public const GIRTH_CHEST = 'girth_chest';
	public const GIRTH_WAIST = 'girth_waist';
	public const GIRTH_ABDOMEN = 'girth_abdomen';
	public const GIRTH_HIP = 'girth_hip';
	public const GIRTH_ARM = 'girth_arm';
	public const GIRTH_ARM_LEFT = 'girth_arm_left';
	public const GIRTH_ARM_RIGHT = 'girth_arm_right';
	public const GIRTH_THIGH = 'girth_thigh';
	public const GIRTH_THIGH_LEFT = 'girth_thigh_left';
	public const GIRTH_THIGH_RIGHT = 'girth_thigh_right';
	public const GIRTH_CALF = 'girth_calf';
	public const GIRTH_CALF_LEFT = 'girth_calf_left';
	public const GIRTH_CALF_RIGHT = 'girth_calf_right';
	public const WAIST_HIP_RATIO = 'waist_hip_ratio';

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
		self::HEART_RATE_VARIABILITY_SLEEP => 'ms',
		self::SPO2_DAY_AVG => '%',
		self::SPO2_DAY_MIN => '%',
		self::RESPIRATORY_RATE_DAY_AVG => '/min',
		self::FLOORS_DESCENDED => '{floors}',
		self::RESTING_CALORIES => 'kcal',
		self::SEDENTARY_DURATION => 's',
		self::ACTIVE_DURATION => 's',
		self::HIGHLY_ACTIVE_DURATION => 's',
		self::WATER_INTAKE => 'mL',
		self::STRESS_AVG => '{score}',
		self::STRESS_MAX => '{score}',
		self::STRESS_REST_DURATION => 's',
		self::STRESS_LOW_DURATION => 's',
		self::STRESS_MEDIUM_DURATION => 's',
		self::STRESS_HIGH_DURATION => 's',
		self::BODY_BATTERY_HIGH => '{score}',
		self::BODY_BATTERY_LOW => '{score}',
		self::BODY_BATTERY_CHARGED => '{score}',
		self::BODY_BATTERY_DRAINED => '{score}',
		self::BODY_BATTERY_SLEEP_GAIN => '{score}',
		self::STRESS_SLEEP_AVG => '{score}',
		self::SPO2_SLEEP_AVG => '%',
		self::SPO2_SLEEP_MIN => '%',
		self::RESPIRATORY_RATE_SLEEP_MIN => '/min',
		self::RESPIRATORY_RATE_SLEEP_MAX => '/min',
		self::NAP_DURATION => 's',
		self::FITNESS_AGE => 'a',
		self::TRAINING_READINESS => '{score}',
		self::WORKOUT_DURATION => 's',
		self::WORKOUT_DISTANCE => 'm',
		self::WORKOUT_CALORIES => 'kcal',
		self::WORKOUT_ELEVATION_GAIN => 'm',
		self::WORKOUT_HEART_RATE_AVG => '/min',
		self::WORKOUT_HEART_RATE_MAX => '/min',
		self::WORKOUT_TRAINING_LOAD => '{score}',
		self::BMI => 'kg/m2',
		self::BLOOD_GLUCOSE => 'mmol/L',
		self::HEART_RATE_VARIABILITY => 'ms',
		self::GIRTH_NECK => 'cm',
		self::GIRTH_SHOULDER => 'cm',
		self::GIRTH_CHEST => 'cm',
		self::GIRTH_WAIST => 'cm',
		self::GIRTH_ABDOMEN => 'cm',
		self::GIRTH_HIP => 'cm',
		self::GIRTH_ARM => 'cm',
		self::GIRTH_ARM_LEFT => 'cm',
		self::GIRTH_ARM_RIGHT => 'cm',
		self::GIRTH_THIGH => 'cm',
		self::GIRTH_THIGH_LEFT => 'cm',
		self::GIRTH_THIGH_RIGHT => 'cm',
		self::GIRTH_CALF => 'cm',
		self::GIRTH_CALF_LEFT => 'cm',
		self::GIRTH_CALF_RIGHT => 'cm',
		self::WAIST_HIP_RATIO => '{ratio}',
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
		self::HEART_RATE_VARIABILITY_SLEEP => 'Heart rate variability (sleep)',
		self::SPO2_DAY_AVG => 'Average blood oxygen (day)',
		self::SPO2_DAY_MIN => 'Lowest blood oxygen (day)',
		self::RESPIRATORY_RATE_DAY_AVG => 'Respiratory rate (day)',
		self::FLOORS_DESCENDED => 'Floors descended (per day)',
		self::RESTING_CALORIES => 'Resting calories (per day)',
		self::SEDENTARY_DURATION => 'Sedentary time (per day)',
		self::ACTIVE_DURATION => 'Active time (per day)',
		self::HIGHLY_ACTIVE_DURATION => 'Highly active time (per day)',
		self::WATER_INTAKE => 'Water intake (per day)',
		self::STRESS_AVG => 'Average stress (day)',
		self::STRESS_MAX => 'Highest stress (day)',
		self::STRESS_REST_DURATION => 'Time at rest (per day)',
		self::STRESS_LOW_DURATION => 'Time in low stress (per day)',
		self::STRESS_MEDIUM_DURATION => 'Time in medium stress (per day)',
		self::STRESS_HIGH_DURATION => 'Time in high stress (per day)',
		self::BODY_BATTERY_HIGH => 'Highest energy reserve (day)',
		self::BODY_BATTERY_LOW => 'Lowest energy reserve (day)',
		self::BODY_BATTERY_CHARGED => 'Energy regained (per day)',
		self::BODY_BATTERY_DRAINED => 'Energy spent (per day)',
		self::BODY_BATTERY_SLEEP_GAIN => 'Energy regained during sleep',
		self::STRESS_SLEEP_AVG => 'Average stress (sleep)',
		self::SPO2_SLEEP_AVG => 'Average blood oxygen (sleep)',
		self::SPO2_SLEEP_MIN => 'Lowest blood oxygen (sleep)',
		self::RESPIRATORY_RATE_SLEEP_MIN => 'Lowest respiratory rate (sleep)',
		self::RESPIRATORY_RATE_SLEEP_MAX => 'Highest respiratory rate (sleep)',
		self::NAP_DURATION => 'Naps',
		self::FITNESS_AGE => 'Fitness age',
		self::TRAINING_READINESS => 'Training readiness',
		self::WORKOUT_DURATION => 'Workout time (per day)',
		self::WORKOUT_DISTANCE => 'Workout distance (per day)',
		self::WORKOUT_CALORIES => 'Workout calories (per day)',
		self::WORKOUT_ELEVATION_GAIN => 'Workout elevation gain (per day)',
		self::WORKOUT_HEART_RATE_AVG => 'Average heart rate (workout)',
		self::WORKOUT_HEART_RATE_MAX => 'Highest heart rate (workout)',
		self::WORKOUT_TRAINING_LOAD => 'Training load (per day)',
		self::BMI => 'Body mass index',
		self::BLOOD_GLUCOSE => 'Blood glucose',
		self::HEART_RATE_VARIABILITY => 'Heart rate variability (day)',
		self::GIRTH_NECK => 'Neck circumference',
		self::GIRTH_SHOULDER => 'Shoulder circumference',
		self::GIRTH_CHEST => 'Chest circumference',
		self::GIRTH_WAIST => 'Waist circumference',
		self::GIRTH_ABDOMEN => 'Abdomen circumference',
		self::GIRTH_HIP => 'Hip circumference',
		self::GIRTH_ARM => 'Arm circumference',
		self::GIRTH_ARM_LEFT => 'Left arm circumference',
		self::GIRTH_ARM_RIGHT => 'Right arm circumference',
		self::GIRTH_THIGH => 'Thigh circumference',
		self::GIRTH_THIGH_LEFT => 'Left thigh circumference',
		self::GIRTH_THIGH_RIGHT => 'Right thigh circumference',
		self::GIRTH_CALF => 'Calf circumference',
		self::GIRTH_CALF_LEFT => 'Left calf circumference',
		self::GIRTH_CALF_RIGHT => 'Right calf circumference',
		self::WAIST_HIP_RATIO => 'Waist-to-hip ratio',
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
			self::SKIN_TEMPERATURE, self::BMI, self::BLOOD_GLUCOSE,
		],
		'girth' => [
			self::GIRTH_NECK, self::GIRTH_SHOULDER, self::GIRTH_CHEST, self::GIRTH_WAIST, self::GIRTH_ABDOMEN, self::GIRTH_HIP,
			self::GIRTH_ARM, self::GIRTH_ARM_LEFT, self::GIRTH_ARM_RIGHT, self::GIRTH_THIGH, self::GIRTH_THIGH_LEFT, self::GIRTH_THIGH_RIGHT,
			self::GIRTH_CALF, self::GIRTH_CALF_LEFT, self::GIRTH_CALF_RIGHT, self::WAIST_HIP_RATIO,
		],
		'heart' => [
			self::BP_SYSTOLIC, self::BP_DIASTOLIC, self::RESTING_HEART_RATE, self::HEART_RATE,
			self::HEART_RATE_DAY_AVG, self::HEART_RATE_DAY_MIN, self::HEART_RATE_DAY_MAX, self::SPO2,
			self::PULSE_WAVE_VELOCITY, self::VASCULAR_AGE, self::VO2_MAX,
			self::HEART_RATE_VARIABILITY_SLEEP, self::SPO2_DAY_AVG, self::SPO2_DAY_MIN, self::RESPIRATORY_RATE_DAY_AVG,
			self::HEART_RATE_VARIABILITY,
		],
		'activity' => [
			self::STEPS, self::DISTANCE, self::FLOORS_CLIMBED, self::ACTIVE_CALORIES, self::TOTAL_CALORIES,
			self::ACTIVITY_LIGHT_DURATION, self::ACTIVITY_MODERATE_DURATION, self::ACTIVITY_INTENSE_DURATION,
			self::FLOORS_DESCENDED, self::RESTING_CALORIES, self::SEDENTARY_DURATION, self::ACTIVE_DURATION, self::HIGHLY_ACTIVE_DURATION, self::WATER_INTAKE,
		],
		'sleep' => [
			self::SLEEP_DURATION, self::SLEEP_SCORE, self::SLEEP_TIME_IN_BED, self::SLEEP_DEEP_DURATION,
			self::SLEEP_LIGHT_DURATION, self::SLEEP_REM_DURATION, self::SLEEP_AWAKE_DURATION, self::SLEEP_LATENCY,
			self::SLEEP_WAKEUPS, self::SNORING_DURATION, self::HEART_RATE_SLEEP_AVG, self::HEART_RATE_SLEEP_MIN,
			self::HEART_RATE_SLEEP_MAX, self::RESPIRATORY_RATE_SLEEP_AVG,
			self::BODY_BATTERY_SLEEP_GAIN, self::STRESS_SLEEP_AVG, self::SPO2_SLEEP_AVG, self::SPO2_SLEEP_MIN, self::RESPIRATORY_RATE_SLEEP_MIN, self::RESPIRATORY_RATE_SLEEP_MAX, self::NAP_DURATION,
		],
		'stress' => [
			self::STRESS_AVG, self::STRESS_MAX, self::STRESS_REST_DURATION, self::STRESS_LOW_DURATION, self::STRESS_MEDIUM_DURATION, self::STRESS_HIGH_DURATION, self::BODY_BATTERY_HIGH, self::BODY_BATTERY_LOW, self::BODY_BATTERY_CHARGED, self::BODY_BATTERY_DRAINED,
		],
		'training' => [
			self::FITNESS_AGE, self::TRAINING_READINESS, self::WORKOUT_DURATION, self::WORKOUT_DISTANCE, self::WORKOUT_CALORIES, self::WORKOUT_ELEVATION_GAIN, self::WORKOUT_HEART_RATE_AVG, self::WORKOUT_HEART_RATE_MAX, self::WORKOUT_TRAINING_LOAD,
		],
	];

	/**
	 * What the charts page shows first in each section. The other types of the
	 * section wait behind "Other measures". Blood pressure is named by its
	 * systolic value, which carries the chart of both.
	 *
	 * @var array<string, list<string>> section => types
	 */
	public const MAIN = [
		'body' => [self::WEIGHT, self::FAT_RATIO, self::MUSCLE_MASS],
		'girth' => [self::GIRTH_WAIST, self::GIRTH_CHEST, self::GIRTH_HIP],
		'heart' => [self::BP_SYSTOLIC, self::RESTING_HEART_RATE, self::VO2_MAX],
		'activity' => [self::STEPS, self::ACTIVE_CALORIES, self::DISTANCE],
		'sleep' => [self::SLEEP_DURATION, self::SLEEP_SCORE, self::SLEEP_DEEP_DURATION],
		'stress' => [self::STRESS_AVG, self::BODY_BATTERY_HIGH],
		'training' => [self::TRAINING_READINESS, self::WORKOUT_DURATION, self::WORKOUT_TRAINING_LOAD],
	];

	/** @var array<string, string> section => English title, translated by the caller */
	public const SECTION_TITLES = [
		'body' => 'Body',
		'girth' => 'Body measurements',
		'heart' => 'Heart',
		'activity' => 'Activity',
		'sleep' => 'Sleep',
		'stress' => 'Stress and energy',
		'training' => 'Training',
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
		self::FLOORS_DESCENDED, self::RESTING_CALORIES, self::SEDENTARY_DURATION, self::ACTIVE_DURATION, self::HIGHLY_ACTIVE_DURATION, self::WATER_INTAKE, self::STRESS_REST_DURATION, self::STRESS_LOW_DURATION, self::STRESS_MEDIUM_DURATION, self::STRESS_HIGH_DURATION, self::BODY_BATTERY_CHARGED, self::BODY_BATTERY_DRAINED, self::NAP_DURATION, self::WORKOUT_DURATION, self::WORKOUT_DISTANCE, self::WORKOUT_CALORIES, self::WORKOUT_ELEVATION_GAIN, self::WORKOUT_TRAINING_LOAD,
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
		'kg/m2' => 'kg/m²',
		'{ratio}' => '',
	];

	/** @var array<string, string> type => English display unit, when the unit alone is ambiguous */
	private const DISPLAY_UNITS_BY_TYPE = [
		self::RESPIRATORY_RATE_SLEEP_AVG => 'breaths/min',
		self::RESPIRATORY_RATE_SLEEP_MIN => 'breaths/min',
		self::RESPIRATORY_RATE_SLEEP_MAX => 'breaths/min',
		self::RESPIRATORY_RATE_DAY_AVG => 'breaths/min',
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
