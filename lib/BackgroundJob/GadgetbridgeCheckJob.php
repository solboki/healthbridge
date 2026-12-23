<?php

declare(strict_types=1);

namespace OCA\HealthBridge\BackgroundJob;

use OCA\HealthBridge\Service\GadgetbridgeWatcher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Reads the Gadgetbridge file of one user, once, when that user asks for
 * it. Done in the background: a large file takes too long for a page.
 */
class GadgetbridgeCheckJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private GadgetbridgeWatcher $watcher,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		if (is_array($argument) && is_string($argument['user'] ?? null)) {
			$this->watcher->check($argument['user'], true);
		}
	}
}
