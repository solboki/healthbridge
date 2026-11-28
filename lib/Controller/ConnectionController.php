<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Db\WorkoutMapper;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Service\SyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Actions of the personal settings page. All of them change data, so all
 * of them keep the default CSRF protection of Nextcloud.
 */
class ConnectionController extends Controller {
	public function __construct(
		IRequest $request,
		private ?string $userId,
		private ConnectionMapper $connections,
		private MeasureMapper $measures,
		private WorkoutMapper $workouts,
		private SyncService $syncService,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 6, period: 600)]
	public function sync(string $provider): JSONResponse {
		$connection = $this->userId === null ? null : $this->connections->findForUser($this->userId, $provider);
		if ($connection === null) {
			return new JSONResponse(['status' => 'not_connected'], Http::STATUS_NOT_FOUND);
		}
		try {
			$changed = $this->syncService->sync($connection, true);
		} catch (ProviderException $e) {
			return new JSONResponse(['status' => $connection->getLastStatus()], Http::STATUS_BAD_GATEWAY);
		}
		return new JSONResponse(['status' => 'ok', 'changed' => $changed]);
	}

	/**
	 * Forget the tokens of a provider. With deleteData=true the measures
	 * imported from that provider are erased too.
	 */
	#[NoAdminRequired]
	public function disconnect(string $provider, bool $deleteData = false): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$connection = $this->connections->findForUser($this->userId, $provider);
		if ($connection !== null) {
			$this->connections->delete($connection);
		}
		$deleted = $deleteData ? $this->measures->deleteForUser($this->userId, $provider) : 0;
		if ($deleteData) {
			$this->workouts->deleteForUser($this->userId, $provider);
		}
		return new JSONResponse(['status' => 'ok', 'deleted' => $deleted]);
	}

	/**
	 * Erase every measure of the current user.
	 */
	#[NoAdminRequired]
	public function purge(): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$deleted = $this->measures->deleteForUser($this->userId);
		$this->workouts->deleteForUser($this->userId);
		// Start again from the full history on the next synchronization.
		foreach ($this->connections->findAllForUser($this->userId) as $connection) {
			$connection->setSyncCursor(0);
			$this->connections->update($connection);
		}
		return new JSONResponse(['status' => 'ok', 'deleted' => $deleted]);
	}
}
