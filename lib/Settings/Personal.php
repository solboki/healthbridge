<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Settings;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Provider\ICredentialProvider;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Controller\ImportController;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Import\GadgetbridgeReader;
use OCA\HealthBridge\Service\GadgetbridgeWatcher;
use OCA\HealthBridge\Service\ImportService;
use OCA\HealthBridge\Service\SourceLinks;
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
		private ImportService $imports,
		private GadgetbridgeWatcher $gadgetbridge,
		private SourceLinks $links,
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
		$connected = [];
		foreach ($this->registry->all() as $id => $provider) {
			$connection = $this->connections->findForUser($userId, $id);
			$connected[$id] = $connection !== null;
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
				'keepsPassword' => $provider instanceof ICredentialProvider && $provider->keepsPassword(),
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

		// What came from files, with a way to erase it source by source.
		$imported = [];
		$counts = $this->measures->countByProvider($userId);
		foreach (ImportSource::NAMES as $id => $name) {
			// A brand that is also connected is erased from its own line, above.
			if (($counts[$id] ?? 0) > 0 && !($connected[$id] ?? false)) {
				$imported[] = [
					'id' => $id,
					'name' => $name,
					'count' => $counts[$id],
					'deleteUrl' => $this->urlGenerator->linkToRoute('healthbridge.import.delete', ['source' => $id]),
				];
			}
		}

		// Sources that hold something can be drawn as one line on the charts page.
		$sourceName = function (string $id): array {
			$provider = $this->registry->get($id);
			// Only the name of a kind of file goes through the translator.
			return ['id' => $id, 'name' => $provider?->getName() ?? (ImportSource::NAMES[$id] ?? $id), 'translate' => $provider === null && ImportSource::isKnown($id)];
		};
		$linkable = [];
		foreach ($counts as $id => $count) {
			if ($count > 0 && ($this->registry->get((string)$id) !== null || ImportSource::isKnown((string)$id))) {
				$linkable[] = $sourceName((string)$id);
			}
		}
		usort($linkable, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
		$linked = [];
		foreach ($this->links->groups($userId) as $group) {
			$linked[] = [
				'sources' => array_map($sourceName, $group),
				'deleteUrl' => $this->urlGenerator->linkToRoute('healthbridge.source_link.delete', ['source' => $group[0]]),
			];
		}

		return [
			'links' => [
				'sources' => $linkable,
				'linked' => $linked,
				'saveUrl' => $this->urlGenerator->linkToRoute('healthbridge.source_link.save'),
			],
			'providers' => $providers,
			'imported' => $imported,
			'import' => [
				'startUrl' => $this->urlGenerator->linkToRoute('healthbridge.import.start'),
				'chunkUrl' => $this->urlGenerator->linkToRoute('healthbridge.import.chunk'),
				'finishUrl' => $this->urlGenerator->linkToRoute('healthbridge.import.finish'),
				'statusUrl' => $this->urlGenerator->linkToRoute('healthbridge.import.status'),
				'status' => ImportController::publicStatus($this->imports->status($userId)),
				'sources' => ImportSource::NAMES,
			],
			'gadgetbridge' => [
				'path' => $this->gadgetbridge->path($userId),
				'state' => array_intersect_key($this->gadgetbridge->state($userId), array_flip(['status', 'time', 'added', 'workouts', 'partial', 'error'])),
				'available' => GadgetbridgeReader::available(),
				'saveUrl' => $this->urlGenerator->linkToRoute('healthbridge.gadgetbridge.save'),
				'checkUrl' => $this->urlGenerator->linkToRoute('healthbridge.gadgetbridge.check'),
			],
			'summary' => $summary,
			'purgeUrl' => $this->urlGenerator->linkToRoute('healthbridge.connection.purge'),
			'csvUrl' => $this->urlGenerator->linkToRoute('healthbridge.export.download', ['format' => 'csv']),
			'jsonUrl' => $this->urlGenerator->linkToRoute('healthbridge.export.download', ['format' => 'json']),
			'mcpUrl' => $this->urlGenerator->getAbsoluteURL($this->urlGenerator->linkToRoute('healthbridge.mcp.message')),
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
