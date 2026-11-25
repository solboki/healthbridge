<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Listener;

use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\MeasureMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * @template-implements IEventListener<Event>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private ConnectionMapper $connections,
		private MeasureMapper $measures,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}
		$userId = $event->getUser()->getUID();
		$this->connections->deleteForUser($userId);
		$this->measures->deleteForUser($userId);
	}
}
