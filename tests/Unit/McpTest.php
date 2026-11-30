<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use DateTimeZone;
use OCA\HealthBridge\Controller\McpController;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Mcp\HealthTools;
use OCA\HealthBridge\Mcp\McpServer;
use OCA\HealthBridge\Service\WorkoutReader;
use OCP\App\IAppManager;
use OCP\IDateTimeZone;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The door for assistants, played by hand: the messages a client sends and
 * what it gets back. No real client is involved here.
 */
class McpTest extends TestCase {
	private MeasureMapper&MockObject $measures;
	private WorkoutReader&MockObject $workouts;
	/** @var list<string> */
	private array $logged = [];
	private string $body = '';
	private string $origin = '';
	private string $authorization = '';

	protected function setUp(): void {
		$this->measures = $this->createMock(MeasureMapper::class);
		$this->workouts = $this->createMock(WorkoutReader::class);
		$this->logged = [];
		$this->origin = '';
		$this->authorization = '';
	}

	private function server(): McpServer {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('0.9.0');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message, array $context = []): void {
			$this->logged[] = $message . ' ' . json_encode($context);
		});
		return new McpServer(new HealthTools($this->measures, $this->workouts), $apps, $logger);
	}

	private function ask(string $method, array $params = [], string|int|null $id = 1, string $user = 'alice'): ?array {
		$message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params];
		if ($id !== null) {
			$message['id'] = $id;
		}
		// Through JSON and back, as over the wire: objects must stay objects.
		$answer = $this->server()->handle($user, $message, new DateTimeZone('Europe/Paris'));
		return $answer === null ? null : json_decode((string)json_encode($answer), true);
	}

	/** Call a tool and give what it answered, decoded. */
	private function tool(string $name, array $arguments = []): array {
		$answer = $this->ask('tools/call', ['name' => $name, 'arguments' => $arguments]);
		self::assertArrayHasKey('result', $answer, json_encode($answer));
		self::assertFalse($answer['result']['isError'], $answer['result']['content'][0]['text']);
		return json_decode($answer['result']['content'][0]['text'], true);
	}

	private function refusal(string $name, array $arguments): string {
		$answer = $this->ask('tools/call', ['name' => $name, 'arguments' => $arguments]);
		self::assertTrue($answer['result']['isError']);
		return $answer['result']['content'][0]['text'];
	}

	private static function measure(string $type, string $provider, float $value, string $at, string $unit = 'kg'): Measure {
		$measure = new Measure();
		$measure->setType($type);
		$measure->setProvider($provider);
		$measure->setValue($value);
		$measure->setUnit($unit);
		$measure->setMeasuredAt((int)strtotime($at));
		return $measure;
	}

	private function controller(?string $user): McpController {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(fn (string $name): string => ['Origin' => $this->origin, 'Authorization' => $this->authorization, 'User-Agent' => "Claude-User/1.0 <x>\n"][$name] ?? '');
		$request->method('getServerHost')->willReturn('cloud.example.org');
		$zone = $this->createMock(IDateTimeZone::class);
		$zone->method('getTimeZone')->willReturn(new DateTimeZone('Europe/Paris'));
		$server = $this->server();
		$logger = $this->createMock(LoggerInterface::class);
		$keep = function (string $message, array $context = []): void {
			foreach ($context as $name => $value) {
				$message = str_replace('{' . $name . '}', (string)$value, $message);
			}
			$this->logged[] = $message;
		};
		$logger->method('warning')->willReturnCallback($keep);
		$logger->method('info')->willReturnCallback($keep);
		return new class($request, $user, $server, $zone, $logger, fn (): string => $this->body) extends McpController {
			public function __construct(IRequest $request, ?string $userId, McpServer $server, IDateTimeZone $zone, LoggerInterface $logger, private \Closure $sent) {
				parent::__construct($request, $userId, $server, $zone, $logger);
			}

			protected function body(): string {
				return ($this->sent)();
			}
		};
	}

	public function testAClientIntroducesItself(): void {
		$answer = $this->ask('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]);

		self::assertSame('2.0', $answer['jsonrpc']);
		self::assertSame(1, $answer['id']);
		self::assertSame('2025-06-18', $answer['result']['protocolVersion']);
		self::assertSame(['tools' => []], $answer['result']['capabilities']);
		self::assertSame('healthbridge', $answer['result']['serverInfo']['name']);
		self::assertSame('0.9.0', $answer['result']['serverInfo']['version']);
		self::assertStringContainsString('health_overview', $answer['result']['instructions']);
		// As JSON, "no option" is an object, not a list.
		self::assertStringContainsString('"capabilities":{"tools":{}}', (string)json_encode($this->server()->handle('alice', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], new DateTimeZone('UTC'))));

		// A version we do not know: we offer ours, the client decides.
		self::assertSame(McpServer::VERSIONS[0], $this->ask('initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion']);
		self::assertSame([], $this->ask('ping', [], 'abc')['result']);
		self::assertSame('abc', $this->ask('ping', [], 'abc')['id']);
	}

	public function testNotificationsGetNoAnswer(): void {
		self::assertNull($this->ask('notifications/initialized', [], null));
		self::assertNull($this->ask('notifications/cancelled', ['requestId' => 4], null));
		self::assertNull($this->server()->handle('alice', ['jsonrpc' => '2.0', 'id' => 3, 'result' => []], new DateTimeZone('UTC')));
	}

	public function testWhatIsNotUnderstoodIsRefusedByTheRules(): void {
		self::assertSame(McpServer::METHOD_NOT_FOUND, $this->ask('resources/list')['error']['code']);
		self::assertSame(McpServer::INVALID_REQUEST, $this->server()->handle('alice', 'hello', new DateTimeZone('UTC'))['error']['code']);
		self::assertSame(McpServer::INVALID_REQUEST, $this->server()->handle('alice', ['id' => 1, 'method' => 'ping'], new DateTimeZone('UTC'))['error']['code']);
		self::assertSame(McpServer::INVALID_REQUEST, $this->server()->handle('alice', ['jsonrpc' => '2.0', 'id' => [1], 'method' => 'ping'], new DateTimeZone('UTC'))['error']['code']);
		self::assertSame(McpServer::INVALID_PARAMS, $this->ask('tools/call', ['name' => 'drop_everything'])['error']['code']);
		self::assertSame(McpServer::INVALID_PARAMS, $this->ask('tools/call', ['name' => 'health_overview', 'arguments' => ['a', 'b']])['error']['code']);
	}

	public function testEveryToolOnlyReads(): void {
		$tools = $this->ask('tools/list')['result']['tools'];

		self::assertSame(['health_overview', 'health_summary', 'health_measures', 'health_workouts'], array_column($tools, 'name'));
		foreach ($tools as $tool) {
			self::assertTrue($tool['annotations']['readOnlyHint']);
			self::assertFalse($tool['annotations']['destructiveHint']);
			self::assertSame('object', $tool['inputSchema']['type']);
			self::assertNotSame('', $tool['description']);
		}
		// An empty set of properties is an object for a JSON schema.
		self::assertStringContainsString('"properties":{}', (string)json_encode((new HealthTools($this->measures, $this->workouts))->describe()[0]));
	}

	public function testTheOverviewTellsWhatThereIs(): void {
		$this->measures->expects(self::once())->method('summaryByType')->with('alice')->willReturn([
			'steps' => ['count' => 300, 'first' => (int)strtotime('2026-01-01T00:00:00+01:00'), 'last' => (int)strtotime('2026-11-27T00:00:00+01:00'), 'value' => 8123.0, 'unit' => '{steps}'],
			'weight' => ['count' => 40, 'first' => (int)strtotime('2022-03-17T07:10:00+01:00'), 'last' => (int)strtotime('2026-11-28T07:02:11+01:00'), 'value' => 71.349999, 'unit' => 'kg'],
		]);
		$this->measures->method('countByProvider')->with('alice')->willReturn(['withings' => 340]);

		$data = $this->tool('health_overview');

		self::assertSame('Europe/Paris', $data['time_zone']);
		self::assertSame(['withings' => 340], $data['sources']);
		self::assertSame(['type', 'label', 'unit', 'kind', 'count', 'first', 'last', 'latest_value'], $data['columns']);
		self::assertSame(['steps', 'Steps (per day)', '{steps}', 'total', 300, '2026-01-01T00:00:00+01:00', '2026-11-27T00:00:00+01:00', 8123], $data['types'][0]);
		self::assertSame(['weight', 'Weight', 'kg', 'reading', 40, '2022-03-17T07:10:00+01:00', '2026-11-28T07:02:11+01:00', 71.35], $data['types'][1]);
	}

	public function testASummaryKeepsSourcesApartAndFollowsTheLocalCalendar(): void {
		$this->measures->expects(self::once())->method('findForUser')
			->with('alice', 'steps', (int)strtotime('2026-10-01T00:00:00+02:00'), (int)strtotime('2026-11-30T23:59:59+01:00'), 5000, 0)
			->willReturn([
				// 23:30 UTC on the 31st is already November in Paris.
				self::measure('steps', 'garmin', 4000, '2026-10-31T23:30:00Z', '{steps}'),
				self::measure('steps', 'withings', 9000, '2026-10-15T00:00:00+02:00', '{steps}'),
				self::measure('steps', 'withings', 5000, '2026-10-16T00:00:00+02:00', '{steps}'),
				self::measure('steps', 'garmin', 6000, '2026-11-02T00:00:00+01:00', '{steps}'),
			]);

		$data = $this->tool('health_summary', ['types' => ['steps'], 'period' => 'month', 'from' => '2026-10-01', 'to' => '2026-11-30']);

		self::assertSame(['type', 'period_start', 'source', 'count', 'min', 'avg', 'max', 'sum'], $data['columns']);
		self::assertSame([
			['steps', '2026-10-01', 'withings', 2, 5000, 7000, 9000, 14000],
			['steps', '2026-11-01', 'garmin', 2, 4000, 5000, 6000, 10000],
		], $data['rows']);
		self::assertSame(['steps' => '{steps}'], $data['units']);
	}

	public function testWeeksStartOnMondayAndLongHistoriesAreReadInPieces(): void {
		$full = array_fill(0, 5000, self::measure('weight', 'withings', 70.0, '2026-11-25T07:00:00+01:00'));
		$this->measures->expects(self::exactly(2))->method('findForUser')->willReturnOnConsecutiveCalls(
			$full,
			[self::measure('weight', 'withings', 73.0, '2026-11-29T07:00:00+01:00'), self::measure('weight', 'withings', 72.0, '2026-11-30T07:00:00+01:00')],
		);

		$rows = $this->tool('health_summary', ['types' => ['weight'], 'period' => 'week'])['rows'];

		// Sunday the 29th closes the week of Monday the 23rd.
		self::assertSame(['weight', '2026-11-23', 'withings', 5001, 70, 70.0006, 73, 350073], $rows[0]);
		self::assertSame(['weight', '2026-11-30', 'withings', 1, 72, 72, 72, 72], $rows[1]);
	}

	public function testASummaryTooLongAsksForAWiderPeriod(): void {
		$days = [];
		for ($day = 0; $day < 3001; $day++) {
			$days[] = self::measure('steps', 'withings', 1.0, '@' . (1500000000 + $day * 86400));
		}
		$this->measures->method('findForUser')->willReturn($days);

		self::assertStringContainsString('longer "period"', $this->refusal('health_summary', ['types' => ['steps'], 'period' => 'day']));
	}

	public function testValuesComeOneByOneWithWhereToGoOn(): void {
		$this->measures->expects(self::once())->method('findForUser')
			->with('alice', 'weight', (int)strtotime('2026-11-01T00:00:00+01:00'), null, 2, 4)
			->willReturn([
				self::measure('weight', 'withings', 71.4, '2026-11-27T07:02:11+01:00'),
				self::measure('weight', 'apple_health', 71.0, '2026-11-28T08:00:00+01:00'),
			]);

		$data = $this->tool('health_measures', ['type' => 'weight', 'from' => '2026-11-01', 'limit' => 2, 'offset' => 4, 'source' => 'withings']);

		self::assertSame('kg', $data['unit']);
		self::assertSame([['2026-11-27T07:02:11+01:00', 71.4, 'withings']], $data['rows']);
		self::assertTrue($data['more']);
		self::assertSame(6, $data['next_offset']);
	}

	public function testWorkoutsComeWithTheirFigures(): void {
		$this->workouts->expects(self::once())->method('list')->with('alice', null, null, 100, 0, true)->willReturn([
			['id' => 'w2', 'provider' => 'garmin', 'sport' => 'running', 'name' => 'Tour du lac', 'started_at' => (int)strtotime('2026-11-27T18:00:00+01:00'),
				'measures' => ['workout_duration' => ['value' => 2710.4, 'unit' => 's'], 'workout_distance' => ['value' => 8000.0, 'unit' => 'm']]],
			['id' => 'w1', 'provider' => 'garmin', 'sport' => 'cycling', 'name' => null, 'started_at' => (int)strtotime('2026-11-20T10:00:00+01:00'), 'measures' => []],
		]);

		$data = $this->tool('health_workouts', ['sport' => 'running']);

		self::assertCount(1, $data['workouts']);
		self::assertSame('2026-11-27T18:00:00+01:00', $data['workouts'][0]['started_at']);
		self::assertSame('Running', $data['workouts'][0]['sport_label']);
		self::assertSame(['value' => 8000, 'unit' => 'm'], $data['workouts'][0]['figures']['workout_distance']);
		self::assertArrayNotHasKey('id', $data['workouts'][0]);
		self::assertFalse($data['more']);
	}

	public function testAWrongRequestIsExplainedToTheAssistant(): void {
		$this->measures->expects(self::never())->method('findForUser');

		self::assertStringContainsString('health_overview', $this->refusal('health_measures', ['type' => 'wieght']));
		// What was sent comes back harmless.
		self::assertStringNotContainsString('<', $this->refusal('health_measures', ['type' => '<script>']));
		self::assertStringContainsString('"from"', $this->refusal('health_measures', ['type' => 'weight', 'from' => 'last tuesday']));
		self::assertStringContainsString('calendar', $this->refusal('health_measures', ['type' => 'weight', 'from' => '2026-02-31']));
		self::assertStringContainsString('after', $this->refusal('health_measures', ['type' => 'weight', 'from' => '2026-03-01', 'to' => '2026-02-01']));
		self::assertStringContainsString('"limit"', $this->refusal('health_measures', ['type' => 'weight', 'limit' => 'all']));
		self::assertStringContainsString('"period"', $this->refusal('health_summary', ['types' => ['weight'], 'period' => 'hour']));
		self::assertStringContainsString('"types"', $this->refusal('health_summary', ['types' => 'weight', 'period' => 'day']));
	}

	public function testABreakdownIsLoggedWithoutAnyValue(): void {
		$this->measures->method('summaryByType')->willThrowException(new \RuntimeException('value 71.4 of alice@example.org'));

		$answer = $this->ask('tools/call', ['name' => 'health_overview']);

		self::assertSame(McpServer::INTERNAL_ERROR, $answer['error']['code']);
		self::assertStringNotContainsString('71.4', json_encode($answer) . implode('', $this->logged));
		self::assertStringContainsString('RuntimeException', implode('', $this->logged));
	}

	public function testOverHttpACallerMustBeSignedIn(): void {
		$this->body = '{"jsonrpc":"2.0","id":1,"method":"tools/list"}';

		$refused = $this->controller(null)->message();
		self::assertSame(401, $refused->getStatus());
		self::assertStringNotContainsString('health_overview', $refused->render());

		$answer = $this->controller('alice')->message();
		self::assertSame(200, $answer->getStatus());
		self::assertCount(4, json_decode($answer->render(), true)['result']['tools']);
	}

	public function testOverHttpTheOtherCases(): void {
		// A notification is taken without a word.
		$this->body = '{"jsonrpc":"2.0","method":"notifications/initialized"}';
		$answer = $this->controller('alice')->message();
		self::assertSame(202, $answer->getStatus());
		self::assertSame('', (string)$answer->render());

		$this->body = '{not json';
		$answer = $this->controller('alice')->message();
		self::assertSame(400, $answer->getStatus());
		self::assertSame(McpServer::PARSE_ERROR, json_decode($answer->render(), true)['error']['code']);

		$this->body = str_repeat(' ', 300000);
		self::assertSame(413, $this->controller('alice')->message()->getStatus());

		// Several messages at once: one answer each, none for the notification.
		$this->body = '[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","method":"notifications/initialized"},{"jsonrpc":"2.0","id":2,"method":"ping"}]';
		self::assertSame([1, 2], array_column(json_decode($this->controller('alice')->message()->render(), true), 'id'));

		// No stream, no session.
		$answer = $this->controller('alice')->unsupported();
		self::assertSame(405, $answer->getStatus());
	}

	public function testOverHttpAPageOfAnotherSiteIsRefused(): void {
		$this->body = '{"jsonrpc":"2.0","id":1,"method":"tools/list"}';

		$this->origin = 'https://evil.example';
		self::assertSame(403, $this->controller('alice')->message()->getStatus());
		$this->origin = 'null';
		self::assertSame(403, $this->controller('alice')->message()->getStatus());
		$this->origin = 'https://cloud.example.org';
		self::assertSame(200, $this->controller('alice')->message()->getStatus());

		// The service of an assistant brings its own credentials: its origin is its business.
		$this->origin = 'https://assistant.example';
		$this->authorization = 'Bearer SECRET-APP-PASSWORD';
		self::assertSame(200, $this->controller('alice')->message()->getStatus());
		// With credentials that Nextcloud did not accept, it is a refusal like any other.
		self::assertSame(401, $this->controller(null)->message()->getStatus());
	}

	public function testRefusalsLeaveATraceWithoutAnySecret(): void {
		$this->body = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}';
		$this->authorization = 'Bearer SECRET-APP-PASSWORD';

		$this->controller(null)->message();
		self::assertSame(['Health Bridge: MCP, refused, nobody signed in; credentials sent: bearer; origin: none; client: Claude-User/1.0 ?x??'], $this->logged);

		$this->logged = [];
		$this->authorization = '';
		$this->origin = 'https://evil.example';
		$this->controller('alice')->message();
		self::assertStringContainsString('request from another site; credentials sent: none; origin: given', $this->logged[0]);

		$this->logged = [];
		$this->origin = '';
		$this->authorization = 'Basic YWxpY2U6U0VDUkVU';
		$this->controller('alice')->message();
		self::assertStringContainsString('a client introduces itself; credentials sent: basic', $this->logged[0]);
		self::assertStringNotContainsString('YWxp', implode('', $this->logged));
	}
}
