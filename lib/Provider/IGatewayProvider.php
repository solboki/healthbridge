<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider;

/**
 * A source reached through a small separate service, which the
 * administrator runs next to Nextcloud and declares in the settings.
 */
interface IGatewayProvider extends ICredentialProvider {
	/**
	 * Check that the gateway answers and accepts the secret.
	 *
	 * @return string version of the gateway
	 * @throws ProviderException
	 */
	public function checkGateway(): string;
}
