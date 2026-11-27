<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Model\MeasureType;
use PHPUnit\Framework\TestCase;

class MeasureTypeTest extends TestCase {
	public function testEveryTypeHasALabelAndEveryLabelIsTranslated(): void {
		$french = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/fr.json'), true)['translations'];
		foreach (array_keys(MeasureType::UNITS) as $type) {
			self::assertArrayHasKey($type, MeasureType::LABELS);
			self::assertArrayHasKey(MeasureType::LABELS[$type], $french);
			// Labels go through IL10N::t(), which treats "%" as a placeholder.
			self::assertStringNotContainsString('%', MeasureType::LABELS[$type]);
		}
		self::assertSame('some_new_type', MeasureType::label('some_new_type'));
	}

	public function testDisplayUnit(): void {
		self::assertSame('mmHg', MeasureType::displayUnit(MeasureType::BP_SYSTOLIC, 'mm[Hg]'));
		self::assertSame('°C', MeasureType::displayUnit(MeasureType::TEMPERATURE, 'Cel'));
		self::assertSame('kg', MeasureType::displayUnit(MeasureType::WEIGHT, 'kg'));
		self::assertSame('bpm', MeasureType::displayUnit(MeasureType::HEART_RATE_SLEEP_AVG, '/min'));
		self::assertSame('breaths/min', MeasureType::displayUnit(MeasureType::RESPIRATORY_RATE_SLEEP_AVG, '/min'));
		self::assertSame('', MeasureType::displayUnit(MeasureType::SLEEP_SCORE, '{score}'));
	}

	public function testTranslatedUnitsAreSafeAndTranslated(): void {
		$french = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/fr.json'), true)['translations'];
		foreach (MeasureType::TRANSLATED_UNITS as $unit) {
			self::assertStringNotContainsString('%', $unit);
			self::assertArrayHasKey($unit, $french);
		}
	}

	public function testHoursAndMinutes(): void {
		self::assertSame([7, 2], MeasureType::hoursAndMinutes(25320.0));
		self::assertSame([0, 10], MeasureType::hoursAndMinutes(600.0));
		self::assertSame([1, 0], MeasureType::hoursAndMinutes(3599.0));
	}

	public function testRankFollowsTheVocabulary(): void {
		self::assertLessThan(MeasureType::rank(MeasureType::STEPS), MeasureType::rank(MeasureType::WEIGHT));
		self::assertSame(PHP_INT_MAX, MeasureType::rank('some_new_type'));
	}

	public function testFormatValueKeepsAtMostTwoDecimals(): void {
		self::assertSame('72.4', MeasureType::formatValue(72.4, 'en_US'));
		self::assertSame('120', MeasureType::formatValue(120.0, 'en_US'));
		self::assertSame('1.83', MeasureType::formatValue(1.8349, 'en_US'));
	}
}
