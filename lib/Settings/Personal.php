<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Settings;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

class Personal implements ISettings {
	public function __construct(
		private ?string $userId,
		private ProviderRegistry $registry,
		private ConnectionMapper $connections,
		private MeasureMapper $measures,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getForm(): TemplateResponse {
		$userId = (string)$this->userId;
		$providers = [];
		foreach ($this->registry->all() as $id => $provider) {
			$connection = $this->connections->findForUser($userId, $id);
			$providers[] = [
				'id' => $id,
				'name' => $provider->getName(),
				'configured' => $provider->isConfigured(),
				'connected' => $connection !== null,
				'status' => $connection?->getLastStatus(),
				'lastSync' => $connection?->getLastSync() ?? 0,
				'connectUrl' => $this->urlGenerator->linkToRoute('healthbridge.oauth.connect', ['provider' => $id]),
				'syncUrl' => $this->urlGenerator->linkToRoute('healthbridge.connection.sync', ['provider' => $id]),
				'disconnectUrl' => $this->urlGenerator->linkToRoute('healthbridge.connection.disconnect', ['provider' => $id]),
			];
		}

		$summary = [];
		foreach ($this->measures->summaryByType($userId) as $type => $row) {
			$summary[] = $row + [
				'label' => MeasureType::label($type),
				// Only our own labels go through the translator: it reads "%" as a placeholder.
				'knownType' => MeasureType::isKnown($type),
				'displayUnit' => MeasureType::displayUnit($row['unit']),
			];
		}

		Util::addScript(Application::APP_ID, 'common');
		Util::addScript(Application::APP_ID, 'personal');
		Util::addStyle(Application::APP_ID, 'settings');

		return new TemplateResponse(Application::APP_ID, 'personal', [
			'providers' => $providers,
			'summary' => $summary,
			'purgeUrl' => $this->urlGenerator->linkToRoute('healthbridge.connection.purge'),
			'csvUrl' => $this->urlGenerator->linkToRoute('healthbridge.export.download', ['format' => 'csv']),
			'jsonUrl' => $this->urlGenerator->linkToRoute('healthbridge.export.download', ['format' => 'json']),
			'apiUrl' => $this->urlGenerator->getAbsoluteURL('/ocs/v2.php/apps/healthbridge/api/v1/measures'),
		], '');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
