<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider;

use OCA\HealthBridge\Model\TokenSet;
use SensitiveParameter;

/**
 * A source that follows OAuth 2.0: the user grants access on the site of
 * the brand, and Health Bridge never sees the password.
 */
interface IOAuthProvider extends IProvider {
	/** URL the user is sent to in order to grant access. */
	public function getAuthorizationUrl(string $state, string $redirectUri): string;

	/**
	 * @throws ProviderException
	 */
	public function exchangeCode(#[SensitiveParameter] string $code, string $redirectUri): TokenSet;
}
