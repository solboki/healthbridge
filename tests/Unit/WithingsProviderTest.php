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

	public function testAuthorizationUrlAsksOnlyForMetrics(): void {
		$url = $this->provider([])->getAuthorizationUrl('abc', 'https://cloud.example/cb');
		parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

		self::assertStringStartsWith('https://account.withings.com/oauth2_user/authorize2?', $url);
		self::assertSame('code', $query['response_type']);
		self::assertSame('my-client', $query['client_id']);
		self::assertSame('user.metrics', $query['scope']);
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

		$result = $provider->fetchMeasures('AT', 1690000000);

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

	public function testInvalidTokenIsReportedAsRevoked(): void {
		$this->expectExceptionCode(ProviderException::AUTH_REVOKED);
		$this->provider([['status' => 343]])->fetchMeasures('AT', 0);
	}

	public function testRateLimit(): void {
		$this->expectExceptionCode(ProviderException::RATE_LIMITED);
		$this->provider([['status' => 601]])->fetchMeasures('AT', 0);
	}

	public function testErrorMessagesNeverLeakSecrets(): void {
		try {
			$this->provider(['<html>gateway error</html>'])->fetchMeasures('SECRET-ACCESS-TOKEN', 0);
			self::fail('An exception was expected');
		} catch (ProviderException $e) {
			self::assertStringNotContainsString('SECRET-ACCESS-TOKEN', $e->getMessage());
			self::assertSame(ProviderException::UNEXPECTED, $e->getCode());
		}
	}
}
