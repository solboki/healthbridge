<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Db\WorkoutMapper;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Service\ImportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Import of a file, from the personal settings page. Every action keeps
 * the default CSRF protection of Nextcloud.
 */
class ImportController extends Controller {
	public function __construct(
		IRequest $request,
		private ?string $userId,
		private ImportService $imports,
		private MeasureMapper $measures,
		private WorkoutMapper $workouts,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	public function start(): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		return new JSONResponse([
			'upload' => $this->imports->start($this->userId),
			'chunkBytes' => ImportService::CHUNK_BYTES,
		]);
	}

	/**
	 * One piece of the file, as the raw body of the request.
	 */
	#[NoAdminRequired]
	public function chunk(string $upload, int $index): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->imports->addChunk($this->userId, $upload, $index, $this->body());
		} catch (ImportException $e) {
			return new JSONResponse(['status' => 'failed', 'error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['status' => 'uploading']);
	}

	#[NoAdminRequired]
	public function finish(string $upload, bool $skipConnected = true): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		try {
			return new JSONResponse(self::publicStatus($this->imports->finish($this->userId, $upload, $skipConnected)));
		} catch (ImportException $e) {
			return new JSONResponse(['status' => 'failed', 'error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	#[NoAdminRequired]
	public function status(): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		return new JSONResponse(self::publicStatus($this->imports->status($this->userId)));
	}

	/**
	 * Erase what was imported from one kind of file.
	 */
	#[NoAdminRequired]
	public function delete(string $source): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		if (!ImportSource::isKnown($source)) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		$deleted = $this->measures->deleteForUser($this->userId, $source);
		$this->workouts->deleteForUser($this->userId, $source);
		return new JSONResponse(['status' => 'ok', 'deleted' => $deleted]);
	}

	/**
	 * What the page needs to know, without the internal details.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	public static function publicStatus(array $state): array {
		return array_intersect_key($state, array_flip(['status', 'time', 'source', 'added', 'workouts', 'partial', 'error']));
	}

	protected function body(): string {
		return (string)file_get_contents('php://input');
	}
}
