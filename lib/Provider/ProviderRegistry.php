<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider;

use OCA\HealthBridge\Provider\Withings\WithingsProvider;

class ProviderRegistry {
	/** @var array<string, IProvider> */
	private array $providers = [];

	public function __construct(WithingsProvider $withings) {
		// Register new providers here.
		$this->providers[$withings->getId()] = $withings;
	}

	public function get(string $id): ?IProvider {
		return $this->providers[$id] ?? null;
	}

	/**
	 * @return array<string, IProvider>
	 */
	public function all(): array {
		return $this->providers;
	}
}
