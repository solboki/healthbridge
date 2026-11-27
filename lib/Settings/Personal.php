<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Settings;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Provider\ICredentialProvider;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Service\SyncService;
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
		Util::addScript(Application::APP_ID, 'common');
		Util::addScript(Application::APP_ID, 'personal');
		Util::addStyle(Application::APP_ID, 'settings');

		return new TemplateResponse(Application::APP_ID, 'personal', $this->parameters(), '');
	}

	/**
	 * Everything the template needs.
	 *
	 * @return array<string, mixed>
	 */
	public function parameters(): array {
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
				// True when this version can read more than what the user granted so far.
				'moreAvailable' => $connection !== null
					&& array_diff($provider->getScopes(), SyncService::scopeList($connection->getScopes())) !== [],
				'lastSync' => $connection?->getLastSync() ?? 0,
				// With an open API the user is sent to the brand; without one,
				// the user signs in from this page.
				'signInHere' => $provider instanceof ICredentialProvider,
				'connectUrl' => $this->urlGenerator->linkToRoute('healthbridge.oauth.connect', ['provider' => $id]),
				'loginUrl' => $this->urlGenerator->linkToRoute('healthbridge.credential.login', ['provider' => $id]),
				'codeUrl' => $this->urlGenerator->linkToRoute('healthbridge.credential.code', ['provider' => $id]),
				'syncUrl' => $this->urlGenerator->linkToRoute('healthbridge.connection.sync', ['provider' => $id]),
				'disconnectUrl' => $this->urlGenerator->linkToRoute('healthbridge.connection.disconnect', ['provider' => $id]),
			];
		}

		$summary = [];
		foreach ($this->measures->summaryByType($userId) as $type => $row) {
			$unit = MeasureType::displayUnit($type, $row['unit']);
			$summary[] = $row + [
				'type' => $type,
				'label' => MeasureType::label($type),
				// Only our own labels and a short list of units go through the
				// translator: it reads "%" as a placeholder.
				'knownType' => MeasureType::isKnown($type),
				'displayUnit' => $unit,
				'translateUnit' => in_array($unit, MeasureType::TRANSLATED_UNITS, true),
				'duration' => $row['unit'] === 's' ? MeasureType::hoursAndMinutes($row['value']) : null,
			];
		}
		usort($summary, static fn (array $a, array $b): int => MeasureType::rank($a['type']) <=> MeasureType::rank($b['type']));

		return [
			'providers' => $providers,
			'summary' => $summary,
			'purgeUrl' => $this->urlGenerator->linkToRoute('healthbridge.connection.purge'),
			'csvUrl' => $this->urlGenerator->linkToRoute('healthbridge.export.download', ['format' => 'csv']),
			'jsonUrl' => $this->urlGenerator->linkToRoute('healthbridge.export.download', ['format' => 'json']),
			'apiUrl' => $this->urlGenerator->getAbsoluteURL('/ocs/v2.php/apps/healthbridge/api/v1/measures'),
		];
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
