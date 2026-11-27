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
	];

	/**
	 * Units as people write them. The API and the exports keep UCUM codes.
	 *
	 * Never pass these to the translator: "%" would be read as a placeholder.
	 * Only "years" is translated, explicitly, in the template.
	 *
	 * @var array<string, string> UCUM unit => English display unit
	 */
	public const DISPLAY_UNITS = [
		'mm[Hg]' => 'mmHg',
		'/min' => 'bpm',
		'Cel' => '°C',
		'a' => 'years',
	];

	public static function isKnown(string $type): bool {
		return isset(self::UNITS[$type]);
	}

	/** English label of a type; an unknown type is returned as is. */
	public static function label(string $type): string {
		return self::LABELS[$type] ?? $type;
	}

	/** English display form of a UCUM unit. */
	public static function displayUnit(string $unit): string {
		return self::DISPLAY_UNITS[$unit] ?? $unit;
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
