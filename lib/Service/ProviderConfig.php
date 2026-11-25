<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use OCA\HealthBridge\AppInfo\Application;
use OCP\IAppConfig;
use SensitiveParameter;

/**
 * Credentials of the developer application that each instance registers
 * with a provider. Set by the administrator.
 */
class ProviderConfig {
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function getClientId(string $provider): string {
		return $this->appConfig->getValueString(Application::APP_ID, $provider . '_client_id');
	}

	public function getClientSecret(string $provider): string {
		return $this->appConfig->getValueString(Application::APP_ID, $provider . '_client_secret');
	}

	public function setClientId(string $provider, string $clientId): void {
		$this->appConfig->setValueString(Application::APP_ID, $provider . '_client_id', trim($clientId));
	}

	public function setClientSecret(string $provider, #[SensitiveParameter] string $clientSecret): void {
		// "sensitive" makes Nextcloud encrypt the value and hide it from config listings.
		$this->appConfig->setValueString(
			Application::APP_ID,
			$provider . '_client_secret',
			trim($clientSecret),
			lazy: false,
			sensitive: true,
		);
	}
}
