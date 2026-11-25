<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use OCA\HealthBridge\Db\Connection;
use OCA\HealthBridge\Model\TokenSet;
use OCP\Security\ICrypto;

/**
 * The only place where tokens are encrypted and decrypted.
 *
 * ICrypto uses the secret of the instance (config.php): a leaked database
 * dump alone does not reveal the tokens.
 */
class TokenVault {
	public function __construct(
		private ICrypto $crypto,
	) {
	}

	public function store(Connection $connection, TokenSet $tokens): void {
		$connection->setAccessToken($this->crypto->encrypt($tokens->accessToken));
		$connection->setRefreshToken($this->crypto->encrypt($tokens->refreshToken));
		$connection->setExpiresAt($tokens->expiresAt);
		if ($tokens->scopes !== '') {
			$connection->setScopes($tokens->scopes);
		}
		if ($tokens->externalUserId !== null) {
			$connection->setExternalUserId($tokens->externalUserId);
		}
	}

	/**
	 * @throws \Exception when the stored value cannot be decrypted
	 */
	public function accessToken(Connection $connection): string {
		return $this->crypto->decrypt((string)$connection->getAccessToken());
	}

	/**
	 * @throws \Exception when the stored value cannot be decrypted
	 */
	public function refreshToken(Connection $connection): string {
		return $this->crypto->decrypt((string)$connection->getRefreshToken());
	}
}
