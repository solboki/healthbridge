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
		}
		self::assertSame('some_new_type', MeasureType::label('some_new_type'));
	}

	public function testDisplayUnit(): void {
		self::assertSame('mmHg', MeasureType::displayUnit('mm[Hg]'));
		self::assertSame('°C', MeasureType::displayUnit('Cel'));
		self::assertSame('kg', MeasureType::displayUnit('kg'));
	}

	public function testFormatValueKeepsAtMostTwoDecimals(): void {
		self::assertSame('72.4', MeasureType::formatValue(72.4, 'en_US'));
		self::assertSame('120', MeasureType::formatValue(120.0, 'en_US'));
		self::assertSame('1.83', MeasureType::formatValue(1.8349, 'en_US'));
	}
}
