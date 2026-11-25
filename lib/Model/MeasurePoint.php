<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

/**
 * A measure as returned by a provider, already normalized.
 */
final class MeasurePoint {
	public function __construct(
		public readonly string $externalId,
		public readonly string $type,
		public readonly float $value,
		public readonly string $unit,
		public readonly int $measuredAt,
	) {
	}
}
