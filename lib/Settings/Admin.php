<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Settings;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Provider\ICredentialProvider;
use OCA\HealthBridge\Provider\IGatewayProvider;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Service\ProviderConfig;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public function __construct(
		private ProviderRegistry $registry,
		private ProviderConfig $config,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getForm(): TemplateResponse {
		$providers = [];
		foreach ($this->registry->all() as $id => $provider) {
			if ($provider instanceof ICredentialProvider && !$provider instanceof IGatewayProvider) {
				// Reached directly with the account of each user: nothing to set up here.
				continue;
			}
			$providers[] = [
				'id' => $id,
				'name' => $provider->getName(),
				'clientId' => $this->config->getClientId($id),
				// The secret itself is never sent to the browser.
				'hasSecret' => $this->config->getClientSecret($id) !== '',
				// A source without an open API is reached through a gateway:
				// the two fields then hold its address and its secret.
				'gateway' => $provider instanceof IGatewayProvider,
				'callbackUrl' => $this->urlGenerator->linkToRouteAbsolute('healthbridge.oauth.callback', ['provider' => $id]),
				'saveUrl' => $this->urlGenerator->linkToRoute('healthbridge.admin.save', ['provider' => $id]),
			];
		}

		Util::addScript(Application::APP_ID, 'common');
		Util::addScript(Application::APP_ID, 'admin');
		Util::addStyle(Application::APP_ID, 'settings');

		return new TemplateResponse(Application::APP_ID, 'admin', ['providers' => $providers], '');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
