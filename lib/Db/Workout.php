<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Db;

use OCP\AppFramework\Db\Entity;

/**
 * What a workout is: its sport, its name, its start. Its figures (time,
 * distance, heart rate...) are measures that carry the same external id.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getProvider()
 * @method void setProvider(string $provider)
 * @method string getExternalId()
 * @method void setExternalId(string $externalId)
 * @method string getSport()
 * @method void setSport(string $sport)
 * @method ?string getName()
 * @method void setName(?string $name)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method int getImportedAt()
 * @method void setImportedAt(int $importedAt)
 */
class Workout extends Entity {
	protected ?string $userId = null;
	protected ?string $provider = null;
	protected ?string $externalId = null;
	protected ?string $sport = null;
	protected ?string $name = null;
	protected ?int $startedAt = null;
	protected ?int $importedAt = null;

	public function __construct() {
		$this->addType('startedAt', 'integer');
		$this->addType('importedAt', 'integer');
	}
}
