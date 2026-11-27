<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Db\WorkoutMapper;

/**
 * Workouts of one user, each with its figures.
 */
class WorkoutReader {
	public function __construct(
		private WorkoutMapper $workouts,
		private MeasureMapper $measures,
	) {
	}

	/**
	 * @return list<array{id: string, provider: string, sport: string, name: ?string, started_at: int, measures: array<string, array{value: float, unit: string}>}>
	 */
	public function list(string $userId, ?int $from, ?int $to, int $limit, int $offset = 0, bool $newestFirst = false): array {
		$rows = $this->workouts->findForUser($userId, $from, $to, $limit, $offset, $newestFirst);
		$figures = [];
		$ids = array_map(static fn ($workout): string => $workout->getExternalId(), $rows);
		foreach ($this->measures->findByExternalIds($userId, $ids) as $measure) {
			$figures[$measure->getProvider() . "\n" . $measure->getExternalId()][$measure->getType()] = [
				'value' => (float)$measure->getValue(),
				'unit' => $measure->getUnit(),
			];
		}
		$list = [];
		foreach ($rows as $workout) {
			$list[] = [
				'id' => $workout->getExternalId(),
				'provider' => $workout->getProvider(),
				'sport' => $workout->getSport(),
				'name' => $workout->getName(),
				'started_at' => $workout->getStartedAt(),
				'measures' => $figures[$workout->getProvider() . "\n" . $workout->getExternalId()] ?? [],
			];
		}
		return $list;
	}

	/**
	 * The same, as the API and the export give it.
	 *
	 * @param array{id: string, provider: string, sport: string, name: ?string, started_at: int, measures: array<string, array{value: float, unit: string}>} $workout
	 * @return array<string, mixed>
	 */
	public static function toPublicArray(array $workout): array {
		return [
			'id' => $workout['id'],
			'provider' => $workout['provider'],
			'sport' => $workout['sport'],
			'name' => $workout['name'],
			'started_at' => gmdate('Y-m-d\TH:i:s\Z', $workout['started_at']),
			// An object even when empty.
			'measures' => (object)$workout['measures'],
		];
	}
}
