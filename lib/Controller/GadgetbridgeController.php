<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Service\GadgetbridgeWatcher;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * The Gadgetbridge file to follow, from the personal settings page. Every
 * action keeps the default CSRF protection of Nextcloud.
 */
class GadgetbridgeController extends Controller {
	public function __construct(
		IRequest $request,
		private ?string $userId,
		private GadgetbridgeWatcher $watcher,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Follow the file or the folder at this place; an empty place stops it.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	public function save(string $path = ''): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->watcher->follow($this->userId, $path);
		} catch (ImportException $e) {
			return new JSONResponse(['status' => 'failed', 'error' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new JSONResponse(['status' => 'ok']);
	}

	/**
	 * Read the file again at the next round of the background jobs.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	public function check(): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$this->watcher->queue($this->userId);
		return new JSONResponse(['status' => 'ok']);
	}
}
