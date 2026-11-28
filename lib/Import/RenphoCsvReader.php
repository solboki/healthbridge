<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Import;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\MeasureType;

/**
 * Reads the CSV file the Renpho app makes from the weigh-ins of a scale:
 * one line per weigh-in, one column per figure, the unit in the title of
 * the column ("Weight(kg)").
 *
 * Columns are found by their title, in English or in French, so that a
 * column added or moved by a new version of the app does no harm.
 */
final class RenphoCsvReader {
	private const MAX_BYTES = 8 * 1024 * 1024;

	/** @var array<string, string> what the column holds => start of its title, lower case */
	private const COLUMNS = [
		'time' => '/^(time of measurement|measurement time|time|date|heure de (la )?mesure|date de (la )?mesure|heure)/',
		MeasureType::WEIGHT => '/^(weight|poids)\b/',
		MeasureType::BMI => '/^(bmi|imc)\b/',
		MeasureType::FAT_RATIO => '/^(body ?fat|graisse corporelle|masse grasse|taux de graisse)/',
		MeasureType::FAT_FREE_MASS => '/^(fat[- ]free|poids (du corps )?sans graisse|masse maigre|masse hors graisse)/',
		MeasureType::MUSCLE_MASS => '/^(muscle mass|masse musculaire)/',
		MeasureType::BONE_MASS => '/^(bone mass|masse osseuse)/',
		MeasureType::HYDRATION => '/^(body water|eau corporelle|taux d.eau)/',
	];

	private const POUND = 0.45359237;

	/** True when the first lines look like a table with a date and a weight. */
	public static function recognizes(string $head): bool {
		$line = strtolower((string)strtok(ltrim($head, "\xEF\xBB\xBF \t\r\n"), "\r\n"));
		return preg_match('/(weight|poids)/', $line) === 1 && preg_match('/(time|date|heure)/', $line) === 1;
	}

	/**
	 * @param DateTimeZone $zone time zone of the user: the file gives local times without saying where
	 * @throws ImportException
	 */
	public function read(string $path, DateTimeZone $zone): ParsedFile {
		$size = filesize($path);
		if ($size === false || $size > self::MAX_BYTES) {
			throw new ImportException(ImportException::TOO_LARGE);
		}
		$text = (string)file_get_contents($path);
		if (!mb_check_encoding($text, 'UTF-8')) {
			$text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
		}
		$text = ltrim($text, "\xEF\xBB\xBF");
		$lines = preg_split('/\r\n|\r|\n/', $text, -1, PREG_SPLIT_NO_EMPTY);
		if ($lines === false || count($lines) < 2) {
			throw new ImportException(ImportException::UNKNOWN_FORMAT);
		}
		$separator = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
		$rows = array_map(static fn (string $line): array => str_getcsv($line, $separator, '"', ''), $lines);

		$columns = [];
		$units = [];
		foreach ($rows[0] as $index => $title) {
			$title = strtolower(trim((string)$title));
			foreach (self::COLUMNS as $what => $pattern) {
				if (!isset($columns[$what]) && preg_match($pattern, $title) === 1) {
					$columns[$what] = $index;
					$units[$what] = preg_match('/\(\s*([^)]+?)\s*\)/', $title, $match) === 1 ? $match[1] : '';
					break;
				}
			}
		}
		if (!isset($columns['time'], $columns[MeasureType::WEIGHT])) {
			throw new ImportException(ImportException::UNKNOWN_FORMAT);
		}
		array_shift($rows);
		$dayFirst = self::dayComesFirst(array_map(static fn (array $row): string => (string)($row[$columns['time']] ?? ''), $rows));

		$points = [];
		foreach ($rows as $row) {
			$time = self::time((string)($row[$columns['time']] ?? ''), $zone, $dayFirst);
			$weight = self::mass($row[$columns[MeasureType::WEIGHT]] ?? null, $units[MeasureType::WEIGHT]);
			if ($time === null || $weight === null || $weight < 1 || $weight > 500) {
				continue;
			}
			$id = 'r:' . $time;
			$points[$id . MeasureType::WEIGHT] = new MeasurePoint($id, MeasureType::WEIGHT, round($weight, 2), 'kg', $time);
			foreach ($columns as $type => $index) {
				if ($type === 'time' || $type === MeasureType::WEIGHT) {
					continue;
				}
				$unit = $units[$type];
				$value = match ($type) {
					MeasureType::BMI, MeasureType::FAT_RATIO => self::number($row[$index] ?? null),
					// The app gives body water as a share of the weight; we store kilograms.
					MeasureType::HYDRATION => $unit === '%' || $unit === ''
						? (self::number($row[$index] ?? null) === null ? null : self::number($row[$index]) * $weight / 100)
						: self::mass($row[$index], $unit),
					default => self::mass($row[$index] ?? null, $unit),
				};
				if ($value === null || $value <= 0 || $value > 500) {
					continue;
				}
				$points[$id . $type] = new MeasurePoint($id, $type, round($value, 2), MeasureType::UNITS[$type], $time);
			}
		}
		if ($points === []) {
			throw new ImportException(ImportException::EMPTY);
		}
		return new ParsedFile(ImportSource::RENPHO, array_values($points));
	}

	private static function number(mixed $cell): ?float {
		$text = str_replace([' ', "\u{a0}", ','], ['', '', '.'], trim((string)$cell));
		return is_numeric($text) ? (float)$text : null;
	}

	private static function mass(mixed $cell, string $unit): ?float {
		$value = self::number($cell);
		if ($value === null) {
			return null;
		}
		return match (strtolower($unit)) {
			'lb', 'lbs' => $value * self::POUND,
			'st' => $value * 6.35029318,
			'g' => $value / 1000,
			default => $value,
		};
	}

	/**
	 * "03/04/2024" is the 4th of March for some and the 3rd of April for
	 * others. Look at the whole file: a number above 12 settles it.
	 *
	 * @param list<string> $dates
	 */
	private static function dayComesFirst(array $dates): bool {
		foreach ($dates as $date) {
			if (preg_match('/^\s*(\d{1,2})[.\/-](\d{1,2})[.\/-]\d{2,4}/', $date, $match) === 1) {
				if ((int)$match[1] > 12) {
					return true;
				}
				if ((int)$match[2] > 12) {
					return false;
				}
			}
		}
		return false;
	}

	private static function time(string $text, DateTimeZone $zone, bool $dayFirst): ?int {
		if (preg_match('/^\s*(\d{1,4})[.\/-](\d{1,2})[.\/-](\d{1,4})(?:[ ,T]+(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AaPp][Mm])?)?\s*$/', $text, $m) !== 1) {
			return null;
		}
		if (strlen($m[1]) === 4) {
			[$year, $month, $day] = [(int)$m[1], (int)$m[2], (int)$m[3]];
		} else {
			$year = (int)$m[3] < 100 ? 2000 + (int)$m[3] : (int)$m[3];
			[$day, $month] = $dayFirst ? [(int)$m[1], (int)$m[2]] : [(int)$m[2], (int)$m[1]];
		}
		$hour = (int)($m[4] ?? 12);
		if (isset($m[7])) {
			$hour = $hour % 12 + (strtolower($m[7]) === 'pm' ? 12 : 0);
		}
		if (!checkdate($month, $day, $year) || $year < 2000 || $hour > 23) {
			return null;
		}
		$date = (new DateTimeImmutable('now', $zone))->setDate($year, $month, $day)->setTime($hour, (int)($m[5] ?? 0), (int)($m[6] ?? 0));
		return $date->getTimestamp();
	}
}
