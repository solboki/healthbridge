<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider;

use OCA\HealthBridge\Model\LoginStep;
use OCA\HealthBridge\Model\TokenSet;
use SensitiveParameter;

/**
 * A source without an open API: the user signs in from Health Bridge with
 * the e-mail and password of the brand account. Unless keepsPassword() says
 * otherwise they are used once and never stored; only the resulting session
 * is kept, encrypted like any other token.
 */
interface ICredentialProvider extends IProvider {
	/**
	 * @throws ProviderException
	 */
	public function login(#[SensitiveParameter] string $email, #[SensitiveParameter] string $password): LoginStep;

	/**
	 * Finish a login that asked for a verification code.
	 *
	 * @param string $pendingState what login() returned in LoginStep, unchanged
	 * @throws ProviderException
	 */
	public function completeLogin(#[SensitiveParameter] string $pendingState, #[SensitiveParameter] string $code): TokenSet;

	/**
	 * True when Health Bridge keeps the password, encrypted, to sign in again
	 * on its own. Needed for a brand that ends the session whenever the user
	 * signs in elsewhere. The sign-in form tells the user so.
	 */
	public function keepsPassword(): bool;
}
