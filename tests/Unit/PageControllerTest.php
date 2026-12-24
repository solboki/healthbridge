<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use DateTimeZone;
use OCA\HealthBridge\Controller\PageController;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Provider\Garmin\GarminProvider;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Provider\Withings\WithingsProvider;
use OCA\HealthBridge\Service\WorkoutReader;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDateTimeZone;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../template_functions.php';

class PageControllerTest extends TestCase {
	/** Stand-in for Renpho, when a test needs one. */
	private ?\OCA\HealthBridge\Provider\Renpho\RenphoProvider $renpho = null;
	/** 27 November 2026, 17:00 UTC. */
	private const NOW = 1795798800;

	/** @var list<list<string>> sources the user linked */
	private array $linked = [];

	private MeasureMapper&MockObject $measures;
	private WorkoutReader&MockObject $workouts;
	private IL10N&MockObject $l10n;

	private function controller(?string $userId = 'alice'): PageController {
		$this->measures = $this->createMock(MeasureMapper::class);
		$this->workouts = $this->createMock(WorkoutReader::class);
		$withings = $this->createMock(WithingsProvider::class);
		$withings->method('getId')->willReturn('withings');
		$withings->method('getName')->willReturn('Withings');
		$garmin = $this->createMock(GarminProvider::class);
		$garmin->method('getId')->willReturn('garmin');
		$garmin->method('getName')->willReturn('Garmin');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);
		$zone = $this->createMock(IDateTimeZone::class);
		$zone->method('getTimeZone')->willReturn(new DateTimeZone('Europe/Paris'));

		$links = $this->createMock(\OCA\HealthBridge\Service\SourceLinks::class);
		$links->method('groups')->willReturn($this->linked);
		$map = [];
		foreach ($this->linked as $group) {
			foreach ($group as $rank => $id) {
				$map[$id] = [$group[0], $rank];
			}
		}
		$links->method('map')->willReturn($map);

		$french = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/fr.json'), true)['translations'];
		$this->l10n = $this->createMock(IL10N::class);
		// Like Nextcloud: placeholders are filled, so a stray "%" would fail here too.
		$this->l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($french[$text] ?? $text, $parameters),
		);

		return new PageController(
			$this->createMock(IRequest::class), $userId, $this->measures, $this->workouts, new ProviderRegistry($withings, $garmin, $this->renpho ?? new \OCA\HealthBridge\Provider\Renpho\RenphoProvider($this->createMock(\OCP\Http\Client\IClientService::class), $this->createMock(\Psr\Log\LoggerInterface::class))),
			$time, $zone, $this->l10n, $this->createMock(IURLGenerator::class), $links,
		);
	}

	private function measure(string $type, string $provider, float $value, int $at): Measure {
		$measure = new Measure();
		$measure->setType($type);
		$measure->setProvider($provider);
		$measure->setValue($value);
		$measure->setMeasuredAt($at);
		return $measure;
	}

	public function testSeriesOnlyReadsTheSignedInUserAndNamesThingsInFrench(): void {
		$controller = $this->controller();
		$this->measures->expects(self::once())->method('findForUser')
			->with('alice', null, self::NOW - 90 * 86400, self::NOW, 5000, 0)
			->willReturn([
				$this->measure('fat_ratio', 'withings', 18.5, self::NOW - 86400),
				$this->measure('bp_systolic', 'withings', 128.0, self::NOW - 86400),
				$this->measure('bp_diastolic', 'withings', 82.0, self::NOW - 86400),
				$this->measure('steps', 'withings', 8000.0, self::NOW - 86400),
				$this->measure('steps', 'garmin', 8400.0, self::NOW - 86400),
				$this->measure('sleep_duration', 'garmin', 25200.0, self::NOW - 3600),
				$this->measure('respiratory_rate_sleep_avg', 'garmin', 14.0, self::NOW - 3600),
			]);

		$data = $controller->series(90)->getData();

		self::assertSame(90, $data['days']);
		self::assertSame('Europe/Paris', $data['timezone']);
		self::assertSame(['Corps', 'Cœur', 'Activité', 'Sommeil'], array_column($data['sections'], 'title'));
		$charts = [];
		foreach ($data['sections'] as $section) {
			foreach ($section['charts'] as $chart) {
				$charts[$chart['id']] = $chart;
			}
		}
		// The unit "%" must never go through the translator.
		self::assertSame('Taux de masse grasse', $charts['fat_ratio']['title']);
		self::assertSame('%', $charts['fat_ratio']['unit']);
		self::assertSame(['Withings'], array_column($charts['fat_ratio']['series'], 'name'));

		self::assertSame('Tension artérielle', $charts['bp_systolic']['title']);
		self::assertSame('mmHg', $charts['bp_systolic']['unit']);
		self::assertSame(['Systolique', 'Diastolique'], array_column($charts['bp_systolic']['series'], 'name'));

		self::assertSame('pas', $charts['steps']['unit']);
		self::assertTrue($charts['steps']['total']);
		self::assertSame('week', $charts['steps']['bucket']);
		self::assertSame(['Garmin', 'Withings'], array_column($charts['steps']['series'], 'name'));

		// What a section shows first, and what waits behind "Other measures".
		self::assertTrue($charts['fat_ratio']['main']);
		self::assertTrue($charts['bp_systolic']['main']);
		self::assertTrue($charts['steps']['main']);
		self::assertFalse($charts['respiratory_rate_sleep_avg']['main']);
		// The sources to choose from, by name.
		self::assertSame([['id' => 'garmin', 'name' => 'Garmin'], ['id' => 'withings', 'name' => 'Withings']], $data['sources']);
		self::assertSame(0, $data['trend']);
		self::assertSame(0, $charts['steps']['trend']);
		self::assertNull($charts['steps']['window']);

		self::assertTrue($charts['sleep_duration']['duration']);
		self::assertSame('respirations/min', $charts['respiratory_rate_sleep_avg']['unit']);
		self::assertStringNotContainsString('alice', json_encode($data));
	}

	public function testTheTrendViewIsAskedByItsLevel(): void {
		$controller = $this->controller();
		$this->measures->method('findForUser')->willReturn([
			$this->measure('steps', 'garmin', 6000.0, self::NOW - 2 * 86400),
			$this->measure('steps', 'garmin', 9000.0, self::NOW - 86400),
		]);

		$data = $controller->series(90, 2)->getData();
		self::assertSame(2, $data['trend']);
		$steps = $data['sections'][0]['charts'][0];
		self::assertSame(2, $steps['trend']);
		self::assertSame(30, $steps['window']);
		self::assertSame('day', $steps['bucket']);
		self::assertSame([7500.0, 7500.0], array_column($steps['series'][0]['points'], 1));

		// Anything else is the normal view.
		self::assertSame(0, $controller->series(90, 7)->getData()['trend']);
		self::assertSame(14, $controller->series(90, 1)->getData()['sections'][0]['charts'][0]['window']);
		// The strong trend has no window of days.
		$strong = $controller->series(90, 3)->getData()['sections'][0]['charts'][0];
		self::assertSame(3, $strong['trend']);
		self::assertNull($strong['window']);
	}

	public function testEverythingStartsAtTheOldestMeasure(): void {
		$controller = $this->controller();
		$this->measures->method('oldest')->with('alice')->willReturn(1551600000);
		$this->measures->expects(self::once())->method('findForUser')
			->with('alice', null, 1551600000, self::NOW, 5000, 0)->willReturn([]);

		$data = $controller->series(0)->getData();
		self::assertSame(1551600000, $data['from']);
		self::assertSame([], $data['sections']);
	}

	public function testAnUnknownPeriodFallsBackToNinetyDays(): void {
		$controller = $this->controller();
		$this->measures->method('findForUser')->willReturn([]);
		self::assertSame(90, $controller->series(12345)->getData()['days']);
	}

	public function testLargeHistoriesAreReadInChunks(): void {
		$controller = $this->controller();
		$full = array_fill(0, 5000, $this->measure('steps', 'withings', 1.0, self::NOW - 86400));
		$this->measures->expects(self::exactly(2))->method('findForUser')->willReturnOnConsecutiveCalls($full, []);
		self::assertCount(1, $controller->series(30)->getData()['sections']);
	}

	public function testNobodySignedIn(): void {
		self::assertSame(401, $this->controller(null)->series(90)->getStatus());
	}

	public function testThePageTemplateRenders(): void {
		$this->controller();
		$l = $this->l10n;
		$_ = ['seriesUrl' => '/apps/healthbridge/series', 'importStatusUrl' => '/apps/healthbridge/import/status', 'settingsUrl' => '/settings/user/healthbridge', 'periods' => PageController::PERIODS, 'trends' => PageController::TRENDS];
		ob_start();
		try {
			include __DIR__ . '/../../templates/main.php';
		} finally {
			$html = (string)ob_get_clean();
		}

		self::assertStringContainsString('data-series-url="/apps/healthbridge/series"', $html);
		// Where the script asks whether a file is still being read, and what it then says.
		self::assertStringContainsString('data-import-status-url="/apps/healthbridge/import/status"', $html);
		self::assertStringContainsString('<p class="hb-import" role="status" hidden></p>', $html);
		self::assertStringContainsString('data-import-reading="Un fichier que vous avez envoyé est en cours de lecture depuis le {time}.', $html);
		self::assertStringContainsString('data-import-done="Import terminé ({date}). Mesures ajoutées ou corrigées : {added}."', $html);
		foreach (['30 jours', '90 jours', '1 an', 'Tout'] as $label) {
			self::assertStringContainsString($label, $html);
		}
		// Placeholders reach the script as braces, ready to be filled in.
		self::assertStringContainsString('data-hours-minutes="{h} h {m} min"', $html);
		self::assertStringContainsString('data-week-of="Semaine du {date}"', $html);
		self::assertStringContainsString('data-latest="Dernière valeur, {date}"', $html);
		// The trend view and the choice of sources.
		self::assertStringContainsString('<span class="hb-filter-label">Tendance</span>', $html);
		foreach (['Aucune', 'Légère', 'Moyenne', 'Forte'] as $level => $label) {
			self::assertMatchesRegularExpression('/<button type="button" class="hb-trend" data-level="' . $level . '" aria-pressed="false">\s*' . $label . '\s*<\/button>/', $html);
		}
		self::assertStringContainsString('data-trend-strong="tendance de fond"', $html);
		self::assertStringContainsString('<div class="hb-sources" role="group" aria-label="Sources affichées" hidden></div>', $html);
		self::assertStringContainsString('data-others="Autres mesures ({count})"', $html);
		self::assertStringContainsString('data-trend-over="tendance, moyenne sur {days} jours"', $html);
		self::assertStringContainsString('data-trend-change="{change} depuis le {date}"', $html);
		// Every text the script looks up is provided by the page.
		$script = (string)file_get_contents(__DIR__ . '/../../js/charts.js');
		preg_match_all('/\btext\.([a-zA-Z]+)/', $script, $used);
		foreach (array_unique($used[1]) as $key) {
			$attribute = 'data-' . strtolower((string)preg_replace('/([A-Z])/', '-$1', $key)) . '="';
			self::assertStringContainsString($attribute, $html, 'Missing text for the script: ' . $key);
		}
	}

	public function testWorkoutsOfThePeriodAreListedWithTranslatedSports(): void {
		$controller = $this->controller();
		$this->measures->method('findForUser')->willReturn([]);
		$this->workouts->expects(self::once())->method('list')
			->with('alice', self::NOW - 30 * 86400, self::NOW, 100, 0, true)
			->willReturn([
				['id' => 'workout:2', 'provider' => 'garmin', 'sport' => 'trail_running', 'name' => '100 % plaisir', 'started_at' => self::NOW - 3600,
					'measures' => ['workout_duration' => ['value' => 2710.4, 'unit' => 's'], 'workout_distance' => ['value' => 8012.0, 'unit' => 'm']]],
				['id' => 'workout:1', 'provider' => 'garmin', 'sport' => 'underwater_hockey', 'name' => null, 'started_at' => self::NOW - 86400, 'measures' => []],
			]);

		$workouts = $controller->data('alice', 30)['workouts'];

		self::assertSame([
			'time' => self::NOW - 3600, 'sport' => 'Trail', 'name' => '100 % plaisir', 'source' => 'Garmin', 'provider' => 'garmin',
			'duration' => 2710.4, 'distance' => 8012.0, 'calories' => null, 'heartRate' => null,
		], $workouts[0]);
		// A sport that is not listed reads as its code; nothing is lost.
		self::assertSame('Underwater hockey', $workouts[1]['sport']);
		self::assertSame('', $workouts[1]['name']);
	}

	public function testLinkedSourcesShareOneLineOneNameAndOneWorkout(): void {
		$this->linked = [['garmin', 'gadgetbridge']];
		$controller = $this->controller();
		$this->measures->method('findForUser')->willReturn([
			$this->measure('steps', 'garmin', 8000.0, self::NOW - 3 * 86400),
			$this->measure('steps', 'gadgetbridge', 7000.0, self::NOW - 86400),
			$this->measure('steps', 'withings', 6000.0, self::NOW - 86400),
		]);
		$workout = static fn (string $provider, int $at): array => [
			'id' => 'w' . $at, 'provider' => $provider, 'sport' => 'running', 'name' => null, 'started_at' => $at, 'measures' => [],
		];
		$this->workouts->method('list')->willReturn([
			$workout('gadgetbridge', self::NOW - 3600),
			$workout('gadgetbridge', self::NOW - 86400 + 40), // the same run, seen by both
			$workout('garmin', self::NOW - 86400),
			$workout('withings', self::NOW - 86400),
		]);

		$data = $controller->series(30)->getData();

		self::assertSame([['id' => 'garmin', 'name' => 'Garmin + Gadgetbridge'], ['id' => 'withings', 'name' => 'Withings']], $data['sources']);
		$steps = $data['sections'][0]['charts'][0];
		self::assertSame('steps', $steps['id']);
		self::assertSame(['Garmin + Gadgetbridge', 'Withings'], array_column($steps['series'], 'name'));
		self::assertCount(2, $steps['series'][0]['points']);
		self::assertSame(['garmin', 'garmin', 'withings'], array_column($data['workouts'], 'provider'));
		self::assertSame([self::NOW - 3600, self::NOW - 86400, self::NOW - 86400], array_column($data['workouts'], 'time'));
		self::assertSame('Garmin + Gadgetbridge', $data['workouts'][0]['source']);
	}
}
