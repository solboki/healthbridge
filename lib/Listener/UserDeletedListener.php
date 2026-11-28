<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Listener;

use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Db\WorkoutMapper;
use OCA\HealthBridge\Service\ImportService;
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
		private WorkoutMapper $workouts,
		private ImportService $imports,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof UserDeletedEvent)) {
			return;
		}
		$userId = $event->getUser()->getUID();
		$this->connections->deleteForUser($userId);
		$this->measures->deleteForUser($userId);
		$this->workouts->deleteForUser($userId);
		$this->imports->forget($userId);
	}
}
