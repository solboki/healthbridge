<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Provider\ICredentialProvider;
use OCA\HealthBridge\Provider\IGatewayProvider;
use OCA\HealthBridge\Provider\ProviderException;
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
		$impl = $this->registry->get($provider);
		if ($impl === null || ($impl instanceof ICredentialProvider && !$impl instanceof IGatewayProvider)) {
			return new JSONResponse([], Http::STATUS_NOT_FOUND);
		}
		$this->config->setClientId($provider, $clientId);
		if ($clientSecret !== '') {
			$this->config->setClientSecret($provider, $clientSecret);
		}
		$answer = ['status' => 'ok'];
		if ($impl instanceof IGatewayProvider) {
			// Tell the administrator at once whether the gateway answers.
			try {
				$answer['gateway'] = 'ok';
				$answer['gatewayVersion'] = $impl->checkGateway();
			} catch (ProviderException $e) {
				$answer['gateway'] = $e->getCode() === ProviderException::NOT_CONFIGURED ? 'refused' : 'unreachable';
			}
		}
		return new JSONResponse($answer);
	}
}
