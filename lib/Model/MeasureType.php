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

	public static function isKnown(string $type): bool {
		return isset(self::UNITS[$type]);
	}
}
