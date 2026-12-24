<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Service\SourceLinks;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Sources shown as one on the charts page, from the personal settings page.
 * Every action keeps the default CSRF protection of Nextcloud.
 */
class SourceLinkController extends Controller {
	public function __construct(
		IRequest $request,
		private ?string $userId,
		private SourceLinks $links,
		private ProviderRegistry $registry,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Draw $second on the line of $first.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	public function save(string $first = '', string $second = ''): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		if (!$this->known($first) || !$this->known($second) || !$this->links->link($this->userId, $first, $second)) {
			return new JSONResponse(['status' => 'failed'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['status' => 'ok']);
	}

	/**
	 * Undo the link that holds this source.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	public function delete(string $source): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		$this->links->unlink($this->userId, $source);
		return new JSONResponse(['status' => 'ok']);
	}

	private function known(string $id): bool {
		return $this->registry->get($id) !== null || ImportSource::isKnown($id);
	}
}
