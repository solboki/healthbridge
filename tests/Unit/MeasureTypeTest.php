<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\Sport;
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

	public function testEveryTypeTheGarminGatewaySendsIsKnown(): void {
		$file = __DIR__ . '/../../garmin-gateway/healthbridge_garmin/mapping.py';
		if (!is_file($file)) {
			self::markTestSkipped('The gateway is not part of this copy.');
		}
		$source = (string)file_get_contents($file);
		// Tables: "garminField": ("type", factor). Single points: "type": "type".
		preg_match_all('/\("([a-z0-9_]+)", [0-9.]+\)|"type": "([a-z0-9_]+)"|, "([a-z0-9_]+)"\)[,)]/', $source, $matches);
		$types = array_unique(array_filter(array_merge($matches[1], $matches[2], $matches[3])));
		self::assertGreaterThan(60, count($types));
		foreach ($types as $type) {
			// A type the application does not know would be dropped without a word.
			self::assertTrue(MeasureType::isKnown($type), $type);
		}
	}

	public function testEverySportIsTranslatedAndSafe(): void {
		$french = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/fr.json'), true)['translations'];
		foreach (Sport::LABELS as $code => $label) {
			self::assertSame($code, Sport::code($code));
			self::assertArrayHasKey($label, $french);
			self::assertStringNotContainsString('%', $label);
		}
		self::assertSame('Underwater hockey', Sport::label('underwater_hockey'));
		self::assertSame('other', Sport::code('Trail Running'));
		self::assertSame('other', Sport::code(12));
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
