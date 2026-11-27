<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

/**
 * A workout as returned by a provider. Its figures travel as measure points
 * with the same external id.
 */
final class WorkoutInfo {
	public function __construct(
		public readonly string $externalId,
		public readonly string $sport,
		public readonly ?string $name,
		public readonly int $startedAt,
	) {
	}
}
