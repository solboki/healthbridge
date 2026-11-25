<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Service\ProviderConfig;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use SensitiveParameter;

/**
 * No attribute on purpose: Nextcloud then requires an administrator and a
 * valid CSRF token.
 */
class AdminController extends Controller {
	public function __construct(
		IRequest $request,
		private ProviderRegistry $registry,
		private ProviderConfig $config,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * An empty secret keeps the stored one: the page never receives it back.
	 */
	public function save(string $provider, string $clientId = '', #[SensitiveParameter] string $clientSecret = ''): JSONResponse {
		if ($this->registry->get($provider) === null) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		$this->config->setClientId($provider, $clientId);
		if ($clientSecret !== '') {
			$this->config->setClientSecret($provider, $clientSecret);
		}
		return new JSONResponse(['status' => 'ok']);
	}
}
