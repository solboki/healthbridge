<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use DateTimeZone;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Import\RenphoCsvReader;
use PHPUnit\Framework\TestCase;

class RenphoCsvReaderTest extends TestCase {
	/** @var list<string> */
	private array $files = [];

	protected function tearDown(): void {
		array_map('unlink', array_filter($this->files, 'is_file'));
	}

	/**
	 * @return array<string, array<string, array{0: float, 1: int}>>
	 */
	private function read(string $content, string $zone = 'Europe/Paris'): array {
		$path = tempnam(sys_get_temp_dir(), 'hb') . '.csv';
		file_put_contents($path, $content);
		$this->files[] = $path;
		self::assertTrue(RenphoCsvReader::recognizes(substr($content, 0, 2000)));
		$parsed = (new RenphoCsvReader())->read($path, new DateTimeZone($zone));
		self::assertSame('renpho', $parsed->source);
		$index = [];
		foreach ($parsed->points as $point) {
			$index[$point->type][$point->externalId] = [$point->value, $point->measuredAt];
		}
		return $index;
	}

	public function testTheFileOfTheAppIsRead(): void {
		$index = $this->read(
			"\xEF\xBB\xBFTime of Measurement,Weight(kg),BMI,Body Fat(%),Fat-free Body Weight(kg),Subcutaneous Fat(%),Visceral Fat,Body Water(%),Skeletal Muscle(%),Muscle Mass(kg),Bone Mass(kg),Protein(%),BMR(kcal),Metabolic Age,Remarks\r\n"
			. "2024.01.15 07:32:10,75.20,23.2,21.3,59.18,18.9,8,56.8,50.6,56.2,2.98,17.9,1648,36,--\r\n"
			. "2024.07.16 07:00:00,74.8,23.1,--,--,--,--,--,--,--,--,--,--,--,after holidays\r\n"
			. "not a date,74.8,23.1,,,,,,,,,,,,\r\n",
		);
		$winter = gmmktime(6, 32, 10, 1, 15, 2024);
		$summer = gmmktime(5, 0, 0, 7, 16, 2024);
		self::assertSame(['r:' . $winter => [75.2, $winter], 'r:' . $summer => [74.8, $summer]], $index['weight']);
		self::assertSame(23.2, $index['bmi']['r:' . $winter][0]);
		self::assertSame(21.3, $index['fat_ratio']['r:' . $winter][0]);
		self::assertSame(59.18, $index['fat_free_mass']['r:' . $winter][0]);
		self::assertSame(56.2, $index['muscle_mass']['r:' . $winter][0]);
		self::assertSame(2.98, $index['bone_mass']['r:' . $winter][0]);
		// 56.8 % of 75.2 kg.
		self::assertSame(42.71, $index['hydration']['r:' . $winter][0]);
		self::assertCount(1, $index['fat_ratio'], 'An empty cell is no measure');
		self::assertSame(['weight', 'bmi', 'fat_ratio', 'fat_free_mass', 'hydration', 'muscle_mass', 'bone_mass'], array_keys($index));
	}

	public function testPoundsFrenchTitlesAndOtherDates(): void {
		$index = $this->read(
			"Heure de mesure;Poids(lb);IMC;Graisse corporelle(%)\n"
			. "15/01/2024 07:30;165,8;23,2;21,3\n"
			. "03/02/2024 07:30;165,0;23,1;21,0\n",
		);
		$first = gmmktime(6, 30, 0, 1, 15, 2024);
		// The first line settles that the day comes first: 3 February, not 2 March.
		$second = gmmktime(6, 30, 0, 2, 3, 2024);
		self::assertSame([75.21, $first], $index['weight']['r:' . $first]);
		self::assertSame([74.84, $second], $index['weight']['r:' . $second]);
		self::assertSame(21.3, $index['fat_ratio']['r:' . $first][0]);

		$american = $this->read("Time,Weight(kg)\n\"1/15/24, 7:30 PM\",75\n", 'UTC');
		self::assertSame(gmmktime(19, 30, 0, 1, 15, 2024), array_values($american['weight'])[0][1]);
	}

	public function testOtherTablesAreRefused(): void {
		self::assertFalse(RenphoCsvReader::recognizes("name,email\nAlice,a@example.org\n"));
		$path = tempnam(sys_get_temp_dir(), 'hb') . '.csv';
		$this->files[] = $path;

		file_put_contents($path, "Date,Height\n2024-01-15,180\n");
		try {
			(new RenphoCsvReader())->read($path, new DateTimeZone('UTC'));
			self::fail('Accepted');
		} catch (ImportException $e) {
			self::assertSame(ImportException::UNKNOWN_FORMAT, $e->getMessage());
		}

		file_put_contents($path, "Date,Weight(kg)\nyesterday,75\n2024-01-15,\n");
		try {
			(new RenphoCsvReader())->read($path, new DateTimeZone('UTC'));
			self::fail('Accepted');
		} catch (ImportException $e) {
			self::assertSame(ImportException::EMPTY, $e->getMessage());
		}
	}
}
