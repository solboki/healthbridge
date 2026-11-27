<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Service\WorkoutReader;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Read-only API for third-party tools.
 *
 * A caller only ever sees the measures of the account it authenticated
 * with. There is no write endpoint.
 */
class MeasureApiController extends OCSController {
	private const MAX_LIMIT = 5000;

	public function __construct(
		IRequest $request,
		private ?string $userId,
		private MeasureMapper $measures,
		private WorkoutReader $workouts,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * GET /ocs/v2.php/apps/healthbridge/api/v1/measures
	 *
	 * @param ?string $type one of the types returned by /types
	 * @param ?string $from ISO 8601 date or Unix timestamp, inclusive
	 * @param ?string $to ISO 8601 date or Unix timestamp, inclusive
	 */
	#[NoAdminRequired]
	public function index(?string $type = null, ?string $from = null, ?string $to = null, int $limit = 500, int $offset = 0): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_UNAUTHORIZED);
		}
		if ($type !== null && !MeasureType::isKnown($type)) {
			return new DataResponse(['message' => 'Unknown type'], Http::STATUS_BAD_REQUEST);
		}
		$fromTs = self::parseDate($from);
		$toTs = self::parseDate($to);
		if (($from !== null && $fromTs === null) || ($to !== null && $toTs === null)) {
			return new DataResponse(['message' => 'Invalid date'], Http::STATUS_BAD_REQUEST);
		}
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$offset = max(0, $offset);

		$rows = $this->measures->findForUser($this->userId, $type, $fromTs, $toTs, $limit, $offset);
		return new DataResponse([
			'measures' => array_map(static fn (Measure $m): array => $m->toPublicArray(), $rows),
			'limit' => $limit,
			'offset' => $offset,
			'more' => count($rows) === $limit,
		]);
	}

	/**
	 * GET /ocs/v2.php/apps/healthbridge/api/v1/workouts
	 *
	 * Each workout comes with its sport, its name and its figures.
	 *
	 * @param ?string $from ISO 8601 date or Unix timestamp, inclusive
	 * @param ?string $to ISO 8601 date or Unix timestamp, inclusive
	 */
	#[NoAdminRequired]
	public function workouts(?string $from = null, ?string $to = null, int $limit = 500, int $offset = 0): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$fromTs = self::parseDate($from);
		$toTs = self::parseDate($to);
		if (($from !== null && $fromTs === null) || ($to !== null && $toTs === null)) {
			return new DataResponse(['message' => 'Invalid date'], Http::STATUS_BAD_REQUEST);
		}
		$limit = max(1, min(self::MAX_LIMIT, $limit));
		$offset = max(0, $offset);
		$rows = $this->workouts->list($this->userId, $fromTs, $toTs, $limit, $offset);
		return new DataResponse([
			'workouts' => array_map(WorkoutReader::toPublicArray(...), $rows),
			'limit' => $limit,
			'offset' => $offset,
			'more' => count($rows) === $limit,
		]);
	}

	/**
	 * GET /ocs/v2.php/apps/healthbridge/api/v1/types
	 */
	#[NoAdminRequired]
	public function types(): DataResponse {
		if ($this->userId === null) {
			return new DataResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$types = [];
		foreach ($this->measures->countByType($this->userId) as $type => $count) {
			$types[] = ['type' => $type, 'unit' => MeasureType::UNITS[$type] ?? '', 'count' => $count];
		}
		return new DataResponse(['types' => $types]);
	}

	public static function parseDate(?string $value): ?int {
		if ($value === null || $value === '') {
			return null;
		}
		if (ctype_digit($value)) {
			return (int)$value;
		}
		$timestamp = strtotime($value);
		return $timestamp === false ? null : $timestamp;
	}
}
