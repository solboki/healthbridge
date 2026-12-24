<?php

declare(strict_types=1);

namespace OCA\HealthBridge\BackgroundJob;

use OCA\HealthBridge\Service\GadgetbridgeWatcher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Every quarter of an hour, looks whether the Gadgetbridge file of each user who
 * follows one has changed, and reads it if so.
 */
class GadgetbridgeJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private GadgetbridgeWatcher $watcher,
	) {
		parent::__construct($time);
		$this->setInterval(900);
	}

	protected function run($argument): void {
		foreach ($this->watcher->users() as $userId) {
			$this->watcher->check($userId);
		}
	}
}
