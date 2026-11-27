<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider;

use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\TokenSet;
use SensitiveParameter;

/**
 * Contract of a data source. Adding a brand means adding one class that
 * implements this interface and registering it in ProviderRegistry.
 */
interface IProvider {
	/** Short lowercase identifier, used in URLs and in the database. */
	public function getId(): string;

	/** Human-readable brand name. */
	public function getName(): string;

	/** True when the administrator has entered the provider credentials. */
	public function isConfigured(): bool;

	/**
	 * Access rights asked from the user. When a new version asks for more,
	 * existing users are invited to connect again.
	 *
	 * @return list<string>
	 */
	public function getScopes(): array;

	/** URL the user is sent to in order to grant access. */
	public function getAuthorizationUrl(string $state, string $redirectUri): string;

	/**
	 * @throws ProviderException
	 */
	public function exchangeCode(#[SensitiveParameter] string $code, string $redirectUri): TokenSet;

	/**
	 * @throws ProviderException
	 */
	public function refresh(#[SensitiveParameter] string $refreshToken): TokenSet;

	/**
	 * Fetch everything created or modified since $cursor (0 = full history).
	 *
	 * @param list<string> $grantedScopes rights the user actually granted;
	 *                                    data outside of them is left out
	 * @throws ProviderException
	 */
	public function fetchMeasures(#[SensitiveParameter] string $accessToken, int $cursor, array $grantedScopes): FetchResult;
}
