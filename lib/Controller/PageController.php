<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\ImportSource;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\Sport;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Service\SeriesBuilder;
use OCA\HealthBridge\Service\SourceLinks;
use OCA\HealthBridge\Service\WorkoutReader;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Util;

/**
 * The charts page. It only ever shows the measures of the signed-in user.
 */
class PageController extends Controller {
	/** Choices of the period filter, in days. 0 means "everything". */
	public const PERIODS = [30, 90, 365, 0];

	/** Choices of the trend filter: none, light, medium, strong. */
	public const TRENDS = [SeriesBuilder::TREND_NONE, SeriesBuilder::TREND_LIGHT, SeriesBuilder::TREND_MEDIUM, SeriesBuilder::TREND_STRONG];

	private const CHUNK = 5000;

	/** The page lists the most recent workouts of the period, not all of them. */
	private const WORKOUTS_SHOWN = 100;

	/** Two linked sources that recorded the same workout start it at most this many seconds apart. */
	private const SAME_WORKOUT = 300;

	/** @var array<string, list<string>> line of linked sources => its sources, the main one first */
	private array $linked = [];

	/** Names of the two lines of the blood pressure chart. */
	private const SHORT_NAMES = [
		MeasureType::BP_SYSTOLIC => 'Systolic',
		MeasureType::BP_DIASTOLIC => 'Diastolic',
	];

	public function __construct(
		IRequest $request,
		private ?string $userId,
		private MeasureMapper $measures,
		private WorkoutReader $workouts,
		private ProviderRegistry $registry,
		private ITimeFactory $time,
		private IDateTimeZone $timeZone,
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
		private SourceLinks $links,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'common');
		Util::addScript(Application::APP_ID, 'chartmath');
		Util::addScript(Application::APP_ID, 'charts');
		Util::addStyle(Application::APP_ID, 'charts');

		return new TemplateResponse(Application::APP_ID, 'main', [
			'seriesUrl' => $this->urlGenerator->linkToRoute('healthbridge.page.series'),
			'importStatusUrl' => $this->urlGenerator->linkToRoute('healthbridge.import.status'),
			'settingsUrl' => $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => Application::APP_ID]),
			'periods' => self::PERIODS,
			'trends' => self::TRENDS,
		]);
	}

	/**
	 * Everything the page draws for one period. Read-only; kept behind the
	 * CSRF check so that no other site can read it on behalf of the user.
	 */
	#[NoAdminRequired]
	public function series(int $days = 90, int $trend = 0): JSONResponse {
		if ($this->userId === null) {
			return new JSONResponse([], Http::STATUS_UNAUTHORIZED);
		}
		return new JSONResponse($this->data($this->userId, in_array($days, self::PERIODS, true) ? $days : 90, in_array($trend, self::TRENDS, true) ? $trend : SeriesBuilder::TREND_NONE));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function data(string $userId, int $days, int $trend = SeriesBuilder::TREND_NONE): array {
		$now = $this->time->getTime();
		$zone = $this->timeZone->getTimeZone();
		$from = $days > 0
			? $now - $days * 86400
			: ($this->measures->oldest($userId) ?? $now - 30 * 86400);

		// Sources the user linked are drawn as one; what is stored is left as it is.
		$links = $this->links->map($userId);
		$this->linked = [];
		foreach ($this->links->groups($userId) as $group) {
			$this->linked[$group[0]] = $group;
		}
		$builder = new SeriesBuilder($from, $now, $zone, $trend, $links);
		for ($offset = 0; ; $offset += self::CHUNK) {
			$rows = $this->measures->findForUser($userId, null, $from, $now, self::CHUNK, $offset);
			foreach ($rows as $row) {
				$builder->add($row->getType(), $row->getProvider(), (float)$row->getValue(), (int)$row->getMeasuredAt());
			}
			if (count($rows) < self::CHUNK) {
				break;
			}
		}

		$sections = [];
		$sources = [];
		foreach ($builder->build() as $section) {
			$charts = [];
			foreach ($section['charts'] as $chart) {
				$charts[] = $this->describe($chart) + [
					'main' => in_array($chart['id'], MeasureType::MAIN[$section['section']] ?? [], true),
					'trend' => $trend,
					'window' => $builder->trendWindow($chart['id']),
				];
				foreach ($chart['series'] as $one) {
					$sources[$one['provider']] = true;
				}
			}
			$sections[] = [
				'id' => $section['section'],
				'title' => $this->l10n->t(MeasureType::SECTION_TITLES[$section['section']]),
				'charts' => $charts,
			];
		}
		$workouts = $this->workoutList($userId, $from, $now, $links);
		foreach ($workouts as $workout) {
			$sources[$workout['provider']] = true;
		}
		// Every source with something in the period, for the filter at the top of the page.
		$named = [];
		foreach (array_keys($sources) as $id) {
			$named[] = ['id' => (string)$id, 'name' => $this->sourceName((string)$id)];
		}
		usort($named, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
		return [
			'from' => $from,
			'to' => $now,
			'days' => $days,
			'trend' => $trend,
			'timezone' => $zone->getName(),
			'sources' => $named,
			'sections' => $sections,
			'workouts' => $workouts,
		];
	}

	/**
	 * @param array<string, array{0: string, 1: int}> $links
	 * @return list<array<string, mixed>>
	 */
	private function workoutList(string $userId, int $from, int $to, array $links = []): array {
		$found = [];
		foreach ($this->workouts->list($userId, $from, $to, self::WORKOUTS_SHOWN, 0, true) as $workout) {
			[$line, $rank] = $links[$workout['provider']] ?? [$workout['provider'], 0];
			$found[] = ['provider' => $line, 'rank' => $rank] + $workout;
		}
		$list = [];
		foreach ($found as $workout) {
			// A workout that two linked sources recorded is listed once, from the first of them.
			foreach ($found as $other) {
				if ($other['provider'] === $workout['provider'] && $other['rank'] < $workout['rank']
					&& abs($other['started_at'] - $workout['started_at']) <= self::SAME_WORKOUT) {
					continue 2;
				}
			}
			$figure = static fn (string $type): ?float => $workout['measures'][$type]['value'] ?? null;
			$list[] = [
				'time' => $workout['started_at'],
				// Only a known sport goes through the translator; a name never does.
				'sport' => Sport::isKnown($workout['sport']) ? $this->l10n->t(Sport::label($workout['sport'])) : Sport::label($workout['sport']),
				'name' => $workout['name'] ?? '',
				'source' => $this->sourceName($workout['provider']),
				'provider' => $workout['provider'],
				'duration' => $figure(MeasureType::WORKOUT_DURATION),
				'distance' => $figure(MeasureType::WORKOUT_DISTANCE),
				'calories' => $figure(MeasureType::WORKOUT_CALORIES),
				'heartRate' => $figure(MeasureType::WORKOUT_HEART_RATE_AVG),
			];
		}
		return $list;
	}

	/** Name of a provider, or of a kind of file the user imported. */
	private function sourceName(string $id): string {
		if (isset($this->linked[$id])) {
			return implode(' + ', array_map(fn (string $one): string => $this->plainName($one), $this->linked[$id]));
		}
		return $this->plainName($id);
	}

	private function plainName(string $id): string {
		$provider = $this->registry->get($id);
		if ($provider !== null) {
			return $provider->getName();
		}
		return ImportSource::isKnown($id) ? $this->l10n->t(ImportSource::NAMES[$id]) : $id;
	}

	/**
	 * Add what people read: titles, units and series names, translated.
	 *
	 * @param array<string, mixed> $chart
	 * @return array<string, mixed>
	 */
	private function describe(array $chart): array {
		$combined = count($chart['types']) > 1;
		$providers = array_unique(array_column($chart['series'], 'provider'));
		$unit = MeasureType::displayUnit($chart['id'], $chart['unit']);

		$series = [];
		foreach ($chart['series'] as $one) {
			$source = $this->sourceName($one['provider']);
			// Name a series by what tells it apart from the others on the chart.
			$parts = [];
			if ($combined) {
				$parts[] = $this->l10n->t(self::SHORT_NAMES[$one['type']] ?? MeasureType::label($one['type']));
			}
			if (count($providers) > 1 || !$combined) {
				$parts[] = $source;
			}
			$series[] = [
				'name' => implode(' · ', $parts),
				'provider' => $one['provider'],
				'points' => $one['points'],
				'latest' => $one['latest'],
			];
		}
		return [
			'id' => $chart['id'],
			'title' => $combined ? $this->l10n->t('Blood pressure') : $this->l10n->t(MeasureType::label($chart['id'])),
			// Only a short list of units may go through the translator: it reads "%" as a placeholder.
			'unit' => in_array($unit, MeasureType::TRANSLATED_UNITS, true) ? $this->l10n->t($unit) : $unit,
			'duration' => $chart['unit'] === 's',
			'total' => $chart['total'],
			'bucket' => $chart['bucket'],
			'series' => $series,
		];
	}
}
