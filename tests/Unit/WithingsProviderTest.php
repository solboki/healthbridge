<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\Withings\WithingsProvider;
use OCA\HealthBridge\Service\ProviderConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;

class WithingsProviderTest extends TestCase {
	/** @var list<array{url: string, options: array}> */
	private array $requests = [];

	/**
	 * @param list<array|string> $answers one decoded answer per expected request
	 */
	private function provider(array $answers, bool $configured = true): WithingsProvider {
		$this->requests = [];
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $url, array $options) use (&$answers) {
			$this->requests[] = ['url' => $url, 'options' => $options];
			$answer = array_shift($answers);
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn(is_string($answer) ? $answer : json_encode($answer));
			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$config = $this->createMock(ProviderConfig::class);
		$config->method('getClientId')->willReturn($configured ? 'my-client' : '');
		$config->method('getClientSecret')->willReturn($configured ? 'my-secret' : '');

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_000_000);

		return new WithingsProvider($clientService, $config, $time);
	}

	public function testAuthorizationUrlAsksOnlyForReadingMetricsAndActivity(): void {
		$url = $this->provider([])->getAuthorizationUrl('abc', 'https://cloud.example/cb');
		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

		self::assertStringStartsWith('https://account.withings.com/oauth2_user/authorize2?', $url);
		self::assertSame('code', $query['response_type']);
		self::assertSame('my-client', $query['client_id']);
		self::assertSame('user.metrics,user.activity', $query['scope']);
		self::assertSame('abc', $query['state']);
		self::assertSame('https://cloud.example/cb', $query['redirect_uri']);
	}

	public function testExchangeCode(): void {
		$provider = $this->provider([[
			'status' => 0,
			'body' => [
				'userid' => 42,
				'access_token' => 'AT',
				'refresh_token' => 'RT',
				'expires_in' => 10800,
				'scope' => 'user.metrics',
			],
		]]);
		$tokens = $provider->exchangeCode('the-code', 'https://cloud.example/cb');

		self::assertSame('AT', $tokens->accessToken);
		self::assertSame('RT', $tokens->refreshToken);
		self::assertSame(1_010_800, $tokens->expiresAt);
		self::assertSame('42', $tokens->externalUserId);

		self::assertSame('https://wbsapi.withings.net/v2/oauth2', $this->requests[0]['url']);
		parse_str($this->requests[0]['options']['body'], $sent);
		self::assertSame('requesttoken', $sent['action']);
		self::assertSame('authorization_code', $sent['grant_type']);
		self::assertSame('the-code', $sent['code']);
		self::assertSame('my-secret', $sent['client_secret']);
	}

	public function testExchangeRefusedWhenNotConfigured(): void {
		$this->expectExceptionCode(ProviderException::NOT_CONFIGURED);
		$this->provider([], false)->exchangeCode('x', 'https://cloud.example/cb');
	}

	public function testFetchMeasuresScalesValuesAndFollowsPages(): void {
		$provider = $this->provider([
			[
				'status' => 0,
				'body' => [
					'updatetime' => 1700000100,
					'more' => 1,
					'offset' => 7,
					'measuregrps' => [[
						'grpid' => 111,
						'date' => 1700000000,
						'measures' => [
							['type' => 1, 'value' => 72400, 'unit' => -3],
							['type' => 6, 'value' => 185, 'unit' => -1],
							['type' => 9999, 'value' => 1, 'unit' => 0], // unknown type: ignored
						],
					]],
				],
			],
			[
				'status' => 0,
				'body' => [
					'updatetime' => 1700000200,
					'more' => 0,
					'measuregrps' => [[
						'grpid' => 112,
						'date' => 1700003600,
						'measures' => [['type' => 10, 'value' => 128, 'unit' => 0]],
					]],
				],
			],
		]);

		$result = $provider->fetchMeasures('AT', 1690000000, ['user.metrics']);

		self::assertCount(3, $result->points);
		self::assertSame(1700000200, $result->cursor);

		[$weight, $fat, $systolic] = $result->points;
		self::assertSame(MeasureType::WEIGHT, $weight->type);
		self::assertSame(72.4, $weight->value);
		self::assertSame('kg', $weight->unit);
		self::assertSame('111', $weight->externalId);
		self::assertSame(1700000000, $weight->measuredAt);
		self::assertSame(18.5, $fat->value);
		self::assertSame(MeasureType::BP_SYSTOLIC, $systolic->type);
		self::assertSame(128.0, $systolic->value);

		self::assertSame('https://wbsapi.withings.net/measure', $this->requests[0]['url']);
		self::assertSame('Bearer AT', $this->requests[0]['options']['headers']['Authorization']);
		parse_str($this->requests[0]['options']['body'], $first);
		parse_str($this->requests[1]['options']['body'], $second);
		self::assertSame('1690000000', $first['lastupdate']);
		self::assertArrayNotHasKey('offset', $first);
		self::assertSame('7', $second['offset']);
	}

	public function testWithoutActivityRightOnlyMeasuresAreRequested(): void {
		$provider = $this->provider([['status' => 0, 'body' => ['updatetime' => 1700000100, 'measuregrps' => []]]]);
		$result = $provider->fetchMeasures('AT', 0, ['user.metrics']);

		self::assertCount(1, $this->requests);
		self::assertSame([], $result->points);
	}

	public function testFetchActivityAndSleep(): void {
		$provider = $this->provider([
			['status' => 0, 'body' => ['updatetime' => 1700000100, 'measuregrps' => []]],
			// Activity, first page: the same day twice, phone then watch.
			['status' => 0, 'body' => ['more' => true, 'offset' => 2, 'activities' => [
				['date' => '2026-11-26', 'timezone' => 'Europe/Paris', 'is_tracker' => false, 'steps' => 9000, 'distance' => 6000.0],
				['date' => '2026-11-26', 'timezone' => 'Europe/Paris', 'is_tracker' => true, 'steps' => 8123,
					'distance' => 5600.4567, 'elevation' => 4, 'soft' => 3600, 'moderate' => 1200, 'intense' => 0,
					'calories' => 310.5, 'totalcalories' => 2210.25, 'hr_average' => 71, 'hr_min' => 0, 'hr_max' => 132],
			]]],
			['status' => 0, 'body' => ['more' => false, 'offset' => 0, 'activities' => [
				['date' => 'yesterday', 'steps' => 1],
				['date' => '2026-11-27', 'timezone' => 'Not/AZone', 'steps' => 12, 'distance' => null],
			]]],
			// Sleep: a tracked night, then a night entered by hand.
			['status' => 0, 'body' => ['more' => false, 'series' => [
				['id' => 555, 'timezone' => 'Europe/Paris', 'startdate' => 1795640000, 'enddate' => 1795667000, 'date' => '2026-11-27',
					'data' => ['total_sleep_time' => 25200, 'total_timeinbed' => 27000, 'lightsleepduration' => 14000,
						'deepsleepduration' => 6200, 'remsleepduration' => 5000, 'wakeupduration' => 1800, 'sleep_latency' => 600,
						'wakeupcount' => 2, 'sleep_score' => 82, 'snoring' => 0, 'hr_average' => 54, 'hr_min' => 47, 'hr_max' => 71,
						'rr_average' => 15, 'asleepduration' => null]],
				['id' => 556, 'enddate' => 1795750000, 'data' => ['total_sleep_time' => null, 'asleepduration' => 21600, 'sleep_score' => 0]],
				['id' => 557, 'data' => ['total_sleep_time' => 1]], // no end date: ignored
			]]],
		]);

		$result = $provider->fetchMeasures('AT', 1690000000, ['user.activity', 'user.metrics']);

		self::assertSame(1700000100, $result->cursor);
		$found = [];
		foreach ($result->points as $point) {
			$found[$point->externalId][$point->type] = [$point->value, $point->unit, $point->measuredAt];
		}
		self::assertSame(['activity:2026-11-26', 'activity:2026-11-27', 'sleep:555', 'sleep:556'], array_keys($found));

		// The watch wins over the phone. Noon in Paris on 26 November 2026 is 11:00 UTC.
		$noon = gmmktime(11, 0, 0, 11, 26, 2026);
		$day = $found['activity:2026-11-26'];
		self::assertSame([8123.0, '{steps}', $noon], $day[MeasureType::STEPS]);
		self::assertSame([5600.457, 'm', $noon], $day[MeasureType::DISTANCE]);
		self::assertSame([4.0, '{floors}', $noon], $day[MeasureType::FLOORS_CLIMBED]);
		self::assertSame([3600.0, 's', $noon], $day[MeasureType::ACTIVITY_LIGHT_DURATION]);
		self::assertSame([0.0, 's', $noon], $day[MeasureType::ACTIVITY_INTENSE_DURATION]);
		self::assertSame([310.5, 'kcal', $noon], $day[MeasureType::ACTIVE_CALORIES]);
		self::assertSame([71.0, '/min', $noon], $day[MeasureType::HEART_RATE_DAY_AVG]);
		self::assertArrayNotHasKey(MeasureType::HEART_RATE_DAY_MIN, $day); // 0 means "not measured"
		// Unknown time zone: UTC. Missing fields are left out.
		self::assertSame([MeasureType::STEPS => [12.0, '{steps}', gmmktime(12, 0, 0, 11, 27, 2026)]], $found['activity:2026-11-27']);

		$night = $found['sleep:555'];
		self::assertSame([25200.0, 's', 1795667000], $night[MeasureType::SLEEP_DURATION]);
		self::assertSame([6200.0, 's', 1795667000], $night[MeasureType::SLEEP_DEEP_DURATION]);
		self::assertSame([2.0, '{count}', 1795667000], $night[MeasureType::SLEEP_WAKEUPS]);
		self::assertSame([82.0, '{score}', 1795667000], $night[MeasureType::SLEEP_SCORE]);
		self::assertSame([0.0, 's', 1795667000], $night[MeasureType::SNORING_DURATION]);
		self::assertSame([15.0, '/min', 1795667000], $night[MeasureType::RESPIRATORY_RATE_SLEEP_AVG]);
		self::assertSame([MeasureType::SLEEP_DURATION => [21600.0, 's', 1795750000]], $found['sleep:556']);

		self::assertSame([
			'https://wbsapi.withings.net/measure',
			'https://wbsapi.withings.net/v2/measure',
			'https://wbsapi.withings.net/v2/measure',
			'https://wbsapi.withings.net/v2/sleep',
		], array_column($this->requests, 'url'));
		parse_str($this->requests[1]['options']['body'], $activity);
		parse_str($this->requests[2]['options']['body'], $activityNext);
		parse_str($this->requests[3]['options']['body'], $sleep);
		self::assertSame('getactivity', $activity['action']);
		self::assertSame('1690000000', $activity['lastupdate']);
		self::assertArrayNotHasKey('startdateymd', $activity);
		self::assertStringContainsString('steps', $activity['data_fields']);
		self::assertSame('2', $activityNext['offset']);
		self::assertSame('getsummary', $sleep['action']);
		self::assertSame('1690000000', $sleep['lastupdate']);
		self::assertStringContainsString('total_sleep_time', $sleep['data_fields']);
		self::assertSame('Bearer AT', $this->requests[3]['options']['headers']['Authorization']);
	}

	public function testInvalidTokenIsReportedAsRevoked(): void {
		$this->expectExceptionCode(ProviderException::AUTH_REVOKED);
		$this->provider([['status' => 343]])->fetchMeasures('AT', 0, ['user.metrics']);
	}

	public function testRateLimit(): void {
		$this->expectExceptionCode(ProviderException::RATE_LIMITED);
		$this->provider([['status' => 601]])->fetchMeasures('AT', 0, ['user.metrics']);
	}

	public function testErrorMessagesNeverLeakSecrets(): void {
		try {
			$this->provider(['<html>gateway error</html>'])->fetchMeasures('SECRET-ACCESS-TOKEN', 0, ['user.metrics']);
			self::fail('An exception was expected');
		} catch (ProviderException $e) {
			self::assertStringNotContainsString('SECRET-ACCESS-TOKEN', $e->getMessage());
			self::assertSame(ProviderException::UNEXPECTED, $e->getCode());
		}
	}
}
