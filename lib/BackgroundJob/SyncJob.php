<?php

declare(strict_types=1);

namespace OCA\HealthBridge\BackgroundJob;

use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Polls the providers once an hour. Polling is preferred to webhooks:
 * the instance does not need to expose any public endpoint.
 */
class SyncJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ConnectionMapper $connections,
		private SyncService $syncService,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	protected function run($argument): void {
		foreach ($this->connections->findAll() as $connection) {
			if ($connection->getLastStatus() === 'reconnect') {
				// The user must grant access again: do not hammer the provider.
				continue;
			}
			try {
				$this->syncService->sync($connection);
			} catch (ProviderException) {
				// Already recorded on the connection and in the log. Next user.
			}
		}
	}
}
