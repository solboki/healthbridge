<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Import;

use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\WorkoutInfo;

/**
 * What was read from a file, ready to be stored.
 */
final class ParsedFile {
	/**
	 * @param string $source one of the ids of ImportSource
	 * @param list<MeasurePoint> $points
	 * @param list<WorkoutInfo> $workouts
	 * @param bool $partial true when the file was damaged and only its beginning was read
	 * @param array<string, int> $unread kinds of data found in the file and left out: name => number of lines.
	 *                                   Names only, never a value.
	 */
	public function __construct(
		public readonly string $source,
		public readonly array $points,
		public readonly array $workouts = [],
		public readonly bool $partial = false,
		public readonly array $unread = [],
	) {
	}
}
