<?php

declare(strict_types=1);

namespace OCA\HealthBridge\BackgroundJob;

use OCA\HealthBridge\Service\ImportService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Reads a large file sent by a user. Runs once, at the next round of the
 * background jobs of Nextcloud.
 */
class ImportJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private ImportService $imports,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		if (is_array($argument) && is_string($argument['user'] ?? null) && is_string($argument['upload'] ?? null)) {
			$this->imports->run($argument['user'], $argument['upload']);
		}
	}
}
