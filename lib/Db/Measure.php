<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One value measured at one moment.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getProvider()
 * @method void setProvider(string $provider)
 * @method string getExternalId()
 * @method void setExternalId(string $externalId)
 * @method string getType()
 * @method void setType(string $type)
 * @method float getValue()
 * @method void setValue(float $value)
 * @method string getUnit()
 * @method void setUnit(string $unit)
 * @method int getMeasuredAt()
 * @method void setMeasuredAt(int $measuredAt)
 * @method int getImportedAt()
 * @method void setImportedAt(int $importedAt)
 */
class Measure extends Entity {
	protected ?string $userId = null;
	protected ?string $provider = null;
	protected ?string $externalId = null;
	protected ?string $type = null;
	protected float $value = 0.0;
	protected ?string $unit = null;
	protected int $measuredAt = 0;
	protected int $importedAt = 0;

	public function __construct() {
		$this->addType('value', 'float');
		$this->addType('measuredAt', 'integer');
		$this->addType('importedAt', 'integer');
	}

	/**
	 * Public representation. The Nextcloud user id is left out on purpose.
	 *
	 * @return array{type: string, value: float, unit: string, measured_at: string, provider: string}
	 */
	public function toPublicArray(): array {
		return [
			'type' => (string)$this->type,
			'value' => $this->value,
			'unit' => (string)$this->unit,
			'measured_at' => gmdate('Y-m-d\TH:i:s\Z', $this->measuredAt),
			'provider' => (string)$this->provider,
		];
	}
}
