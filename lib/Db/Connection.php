<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Link between one Nextcloud user and one provider account.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getProvider()
 * @method void setProvider(string $provider)
 * @method ?string getExternalUserId()
 * @method void setExternalUserId(?string $externalUserId)
 * @method ?string getAccessToken()
 * @method void setAccessToken(?string $accessToken)
 * @method ?string getRefreshToken()
 * @method void setRefreshToken(?string $refreshToken)
 * @method int getExpiresAt()
 * @method void setExpiresAt(int $expiresAt)
 * @method ?string getScopes()
 * @method void setScopes(?string $scopes)
 * @method int getSyncCursor()
 * @method void setSyncCursor(int $syncCursor)
 * @method int getLastSync()
 * @method void setLastSync(int $lastSync)
 * @method ?string getLastStatus()
 * @method void setLastStatus(?string $lastStatus)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 */
class Connection extends Entity {
	protected ?string $userId = null;
	protected ?string $provider = null;
	protected ?string $externalUserId = null;
	protected ?string $accessToken = null;
	protected ?string $refreshToken = null;
	protected int $expiresAt = 0;
	protected ?string $scopes = null;
	protected int $syncCursor = 0;
	protected int $lastSync = 0;
	protected ?string $lastStatus = null;
	protected int $createdAt = 0;

	public function __construct() {
		$this->addType('expiresAt', 'integer');
		$this->addType('syncCursor', 'integer');
		$this->addType('lastSync', 'integer');
		$this->addType('createdAt', 'integer');
	}
}
