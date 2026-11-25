<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

final class FetchResult {
	/**
	 * @param list<MeasurePoint> $points
	 * @param int $cursor value to hand back to the provider on the next run
	 */
	public function __construct(
		public readonly array $points,
		public readonly int $cursor,
	) {
	}
}
