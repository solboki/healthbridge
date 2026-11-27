<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider;

use OCA\HealthBridge\Model\LoginStep;
use OCA\HealthBridge\Model\TokenSet;
use SensitiveParameter;

/**
 * A source without an open API: the user signs in from Health Bridge with
 * the e-mail and password of the brand account. Health Bridge hands them to
 * a gateway and never stores them; only the resulting session is kept,
 * encrypted like any other token.
 */
interface ICredentialProvider extends IProvider {
	/**
	 * @throws ProviderException
	 */
	public function login(#[SensitiveParameter] string $email, #[SensitiveParameter] string $password): LoginStep;

	/**
	 * Finish a login that asked for a verification code.
	 *
	 * @param array<string, mixed> $pendingState what login() returned in LoginStep
	 * @throws ProviderException
	 */
	public function completeLogin(#[SensitiveParameter] array $pendingState, #[SensitiveParameter] string $code): TokenSet;

	/**
	 * Check that the gateway answers and accepts the secret.
	 *
	 * @return string version of the gateway
	 * @throws ProviderException
	 */
	public function checkGateway(): string;
}
