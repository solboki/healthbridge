<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Provider\Garmin\GarminProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Service\ProviderConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;

class GarminProviderTest extends TestCase {
	/** 27 November 2026, 17:00 UTC. */
	private const NOW = 1795798800;

	/** @var list<array{method: string, url: string, options: array}> */
	private array $requests = [];

	/**
	 * @param list<array|\Throwable> $answers one answer per expected request
	 */
	private function provider(array $answers, string $url = 'http://healthbridge-garmin:8765/', string $secret = 'gateway-secret'): GarminProvider {
		$this->requests = [];
		$reply = function (string $method) use (&$answers) {
			return function (string $url, array $options) use ($method, &$answers) {
				$this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
				$answer = array_shift($answers);
				if ($answer instanceof \Throwable) {
					throw $answer;
				}
				$response = $this->createMock(IResponse::class);
				$response->method('getBody')->willReturn(json_encode($answer));
				return $response;
			};
		};
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback($reply('POST'));
		$client->method('get')->willReturnCallback($reply('GET'));
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$config = $this->createMock(ProviderConfig::class);
		$config->method('getClientId')->willReturn($url);
		$config->method('getClientSecret')->willReturn($secret);

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		return new GarminProvider($clientService, $config, $time);
	}

	private function sent(int $index): array {
		return json_decode($this->requests[$index]['options']['body'], true);
	}

	public function testConfiguredOnlyWithAProperAddressAndASecret(): void {
		self::assertTrue($this->provider([])->isConfigured());
		self::assertFalse($this->provider([], 'healthbridge-garmin:8765')->isConfigured());
		self::assertFalse($this->provider([], 'ftp://example.org')->isConfigured());
		self::assertFalse($this->provider([], 'http://gateway:8765', '')->isConfigured());
	}

	public function testLoginInTwoSteps(): void {
		$provider = $this->provider([
			['status' => 'needs_code', 'state' => '{"cookies": "abc", "login_params": {}}'],
			['status' => 'ok', 'tokens' => '{"di_token":"t"}'],
		]);

		$step = $provider->login('me@example.org', 'hunter2');
		self::assertTrue($step->needsCode());
		self::assertSame('{"cookies": "abc", "login_params": {}}', $step->pendingState);

		$tokens = $provider->completeLogin($step->pendingState, '123456');
		self::assertSame('{"di_token":"t"}', $tokens->accessToken);
		self::assertGreaterThan(self::NOW + 10 * 365 * 86400, $tokens->expiresAt);

		self::assertSame('http://healthbridge-garmin:8765/v1/login', $this->requests[0]['url']);
		self::assertSame('Bearer gateway-secret', $this->requests[0]['options']['headers']['Authorization']);
		// The gateway sits on a private address, which Nextcloud refuses by default.
		self::assertTrue($this->requests[0]['options']['nextcloud']['allow_local_address']);
		self::assertSame(['email' => 'me@example.org', 'password' => 'hunter2'], $this->sent(0));
		self::assertSame('http://healthbridge-garmin:8765/v1/login/code', $this->requests[1]['url']);
		// The pending state goes back exactly as it came: an empty object stays an object.
		self::assertSame(['state' => '{"cookies": "abc", "login_params": {}}', 'code' => '123456'], $this->sent(1));
	}

	public function testLoginWithoutCode(): void {
		$step = $this->provider([['status' => 'ok', 'tokens' => 'T']])->login('me@example.org', 'pw');
		self::assertFalse($step->needsCode());
		self::assertSame('T', $step->tokens->accessToken);
	}

	public function testGatewayErrorsAreTranslatedAndNeverQuoteSecrets(): void {
		$cases = [
			'auth_failed' => ProviderException::AUTH_REVOKED,
			'auth_revoked' => ProviderException::AUTH_REVOKED,
			'rate_limited' => ProviderException::RATE_LIMITED,
			'unauthorized' => ProviderException::NOT_CONFIGURED,
			'whatever' => ProviderException::UNEXPECTED,
		];
		foreach ($cases as $code => $expected) {
			try {
				$this->provider([['status' => 'error', 'code' => $code, 'message' => 'refused']])->login('me@example.org', 'hunter2');
				self::fail('An exception was expected');
			} catch (ProviderException $e) {
				self::assertSame($expected, $e->getCode(), $code);
				self::assertStringNotContainsString('hunter2', $e->getMessage());
			}
		}

		try {
			$this->provider([new \RuntimeException('POST http://x {"password":"hunter2"}', 0)])->login('me@example.org', 'hunter2');
			self::fail('An exception was expected');
		} catch (ProviderException $e) {
			self::assertSame(ProviderException::UNEXPECTED, $e->getCode());
			self::assertStringNotContainsString('hunter2', $e->getMessage());
		}
		try {
			$this->provider([new \RuntimeException('Unauthorized', 401)])->checkGateway();
			self::fail('An exception was expected');
		} catch (ProviderException $e) {
			self::assertSame(ProviderException::NOT_CONFIGURED, $e->getCode());
		}
	}

	public function testCheckGateway(): void {
		$provider = $this->provider([['status' => 'ok', 'gateway' => '0.1.0', 'library' => '0.3.20']]);
		self::assertSame('0.1.0', $provider->checkGateway());
		self::assertSame('GET', $this->requests[0]['method']);
		self::assertSame('http://healthbridge-garmin:8765/v1/health', $this->requests[0]['url']);
	}

	public function testFirstFetchReadsRecentDaysAndStartsTheHistory(): void {
		$provider = $this->provider([[
			'status' => 'ok',
			'tokens' => 'SESSION-2',
			'failed_days' => [],
			'points' => [
				['external_id' => 'day:2026-11-26', 'type' => 'steps', 'value' => 8123, 'measured_at' => 1795690800],
				['external_id' => 'day:2026-11-20', 'type' => 'resting_heart_rate', 'value' => 52.0, 'measured_at' => 1795172400],
				['external_id' => 'day:2026-11-26', 'type' => 'made_up_type', 'value' => 1, 'measured_at' => 1795690800],
				['external_id' => 'day:2026-11-26', 'type' => 'steps', 'value' => 'many', 'measured_at' => 1795690800],
				['external_id' => 'day:2026-11-26', 'type' => 'steps', 'value' => 1, 'measured_at' => 0],
				'junk',
			],
		]]);

		$result = $provider->fetchMeasures('SESSION-1', 0, []);

		self::assertSame([
			'tokens' => 'SESSION-1',
			'ranges' => [
				['from' => '2026-11-25', 'to' => '2026-11-28'], // two days back, and tomorrow for eastern time zones
				['from' => '2026-11-11', 'to' => '2026-11-24'], // first stretch of history
			],
		], $this->sent(0));
		self::assertCount(2, $result->points);
		self::assertSame(MeasureType::STEPS, $result->points[0]->type);
		self::assertSame(8123.0, $result->points[0]->value);
		self::assertSame('{steps}', $result->points[0]->unit); // the unit is ours, not the gateway's
		self::assertSame('SESSION-2', $result->rotatedTokens->accessToken);
		// Oldest day read: 11 November. Data was found: no empty run.
		self::assertSame(2026111100, $result->cursor);
	}

	public function testHistoryGoesBackwardsAndCountsEmptyRuns(): void {
		$empty = ['status' => 'ok', 'tokens' => 'S', 'failed_days' => [], 'points' => [
			['external_id' => 'day:2026-11-26', 'type' => 'steps', 'value' => 10, 'measured_at' => 1795690800],
		]];
		$provider = $this->provider([$empty, $empty]);

		$result = $provider->fetchMeasures('S', 2026111103, []);
		self::assertSame(['from' => '2026-10-28', 'to' => '2026-11-10'], $this->sent(0)['ranges'][1]);
		// Recent data does not count: this stretch of history was empty.
		self::assertSame(2026102804, $result->cursor);

		// Fifth empty run in a row: the history is considered complete.
		self::assertSame(1, $provider->fetchMeasures('S', 2026102804, [])->cursor);
	}

	public function testWorkoutsAreCheckedLikePoints(): void {
		$provider = $this->provider([['status' => 'ok', 'tokens' => 'S', 'points' => [], 'workouts' => [
			['external_id' => 'workout:1', 'sport' => 'trail_running', 'name' => "  Tour\tdu lac\u{200B} ", 'started_at' => 1795798800],
			['external_id' => 'workout:2', 'sport' => 'DROP TABLE', 'name' => str_repeat('é', 500), 'started_at' => 1795798800],
			['external_id' => 'workout:3', 'sport' => null, 'name' => " \n ", 'started_at' => 1795798800],
			['external_id' => '', 'sport' => 'running', 'name' => 'x', 'started_at' => 1795798800],
			['external_id' => 'workout:5', 'sport' => 'running', 'name' => 'x', 'started_at' => '1795798800'],
			'junk',
		]]]);

		$workouts = $provider->fetchMeasures('S', 1, [])->workouts;

		self::assertCount(3, $workouts);
		self::assertSame(['workout:1', 'trail_running', 'Tour du lac', 1795798800], [$workouts[0]->externalId, $workouts[0]->sport, $workouts[0]->name, $workouts[0]->startedAt]);
		// A sport that does not look like a code is not kept; a name is cut to fit.
		self::assertSame('other', $workouts[1]->sport);
		self::assertSame(200, mb_strlen((string)$workouts[1]->name));
		self::assertSame('other', $workouts[2]->sport);
		self::assertNull($workouts[2]->name);
	}

	public function testAnOlderGatewayWithoutWorkoutsStillWorks(): void {
		$provider = $this->provider([['status' => 'ok', 'tokens' => 'S', 'points' => []]]);
		self::assertSame([], $provider->fetchMeasures('S', 1, [])->workouts);
	}

	public function testCompleteHistoryOnlyReadsRecentDays(): void {
		$provider = $this->provider([['status' => 'ok', 'tokens' => 'S', 'points' => []]]);
		$result = $provider->fetchMeasures('S', 1, []);

		self::assertCount(1, $this->sent(0)['ranges']);
		self::assertSame(1, $result->cursor);
	}

	public function testAFailedDayInTheHistoryIsReadAgain(): void {
		$provider = $this->provider([['status' => 'ok', 'tokens' => 'S', 'points' => [], 'failed_days' => ['2026-11-05']]]);
		self::assertSame(2026111100, $provider->fetchMeasures('S', 2026111100, [])->cursor);

		// A failed recent day does not hold the history back.
		$provider = $this->provider([['status' => 'ok', 'tokens' => 'S', 'points' => [], 'failed_days' => ['2026-11-27']]]);
		self::assertSame(2026102801, $provider->fetchMeasures('S', 2026111100, [])->cursor);
	}

	public function testHistoryStopsAfterFifteenYears(): void {
		$found = ['status' => 'ok', 'tokens' => 'S', 'failed_days' => [], 'points' => [
			['external_id' => 'day:2011-11-20', 'type' => 'steps', 'value' => 10, 'measured_at' => 1321790400],
		]];
		self::assertSame(1, $this->provider([$found])->fetchMeasures('S', 2011120100, [])->cursor);
	}

	public function testAFailedFetchStillHandsTheRenewedSessionBack(): void {
		try {
			$this->provider([['status' => 'error', 'code' => 'rate_limited', 'message' => 'too many requests', 'tokens' => 'SESSION-3']])
				->fetchMeasures('SESSION-2', 1, []);
			self::fail('An exception was expected');
		} catch (ProviderException $e) {
			self::assertSame(ProviderException::RATE_LIMITED, $e->getCode());
			self::assertSame('SESSION-3', $e->rotatedTokens->accessToken);
			self::assertStringNotContainsString('SESSION', $e->getMessage());
		}
	}
}
