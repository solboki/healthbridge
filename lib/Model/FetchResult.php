<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

final class FetchResult {
	/**
	 * @param list<MeasurePoint> $points
	 * @param int $cursor value to hand back to the provider on the next run
	 * @param ?TokenSet $rotatedTokens set when the provider renewed the session while fetching
	 * @param list<WorkoutInfo> $workouts sport and name of the workouts whose figures are among the points
	 */
	public function __construct(
		public readonly array $points,
		public readonly int $cursor,
		public readonly ?TokenSet $rotatedTokens = null,
		public readonly array $workouts = [],
	) {
	}
}
