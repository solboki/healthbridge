<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\Renpho\RenphoProvider;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The servers of Renpho are played by a stand-in that wraps its answers the
 * way they do. Nothing here proves that the real servers still behave so.
 */
class RenphoProviderTest extends TestCase {
	private const KEY = 'ed*wijdi$h6fe3ew';
	private const SESSION = '{"token":"TOKEN-1","user":"4242"}';

	/** @var list<array{url: string, headers: array<string, string>, payload: mixed}> */
	private array $requests = [];

	/** @var list<string> everything written to the log, placeholders filled */
	private array $logged = [];

	private static function wrap(mixed $data): string {
		return base64_encode((string)openssl_encrypt(json_encode($data), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA));
	}

	/**
	 * @param list<array|\Throwable> $answers one answer per expected request
	 */
	private function provider(array $answers): RenphoProvider {
		$this->requests = [];
		$this->logged = [];
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $url, array $options) use (&$answers) {
			$body = json_decode($options['body'], true);
			$clear = openssl_decrypt((string)base64_decode($body['encryptData']), 'aes-128-ecb', self::KEY, OPENSSL_RAW_DATA);
			$this->requests[] = ['url' => $url, 'headers' => $options['headers'], 'payload' => json_decode((string)$clear, true)];
			$answer = array_shift($answers);
			if ($answer instanceof \Throwable) {
				throw $answer;
			}
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn(json_encode($answer));
			return $response;
		});
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		$logger = $this->createMock(LoggerInterface::class);
		$keep = function (string $message, array $context = []): void {
			foreach ($context as $name => $value) {
				$message = str_replace('{' . $name . '}', (string)$value, $message);
			}
			$this->logged[] = $message;
		};
		$logger->method('info')->willReturnCallback($keep);
		$logger->method('warning')->willReturnCallback($keep);

		return new RenphoProvider($clientService, $logger);
	}

	/** A record as the tape measure leaves it: what was not measured is zero. */
	private static function record(int $time, array $values): array {
		$record = ['id' => 9000 + $time % 1000, 'timeStamp' => $time, 'timeZone' => '+1:00', 'userId' => 4242, 'whrValue' => 0, 'custom' => ''];
		foreach (['neck', 'shoulder', 'chest', 'waist', 'hip', 'abdomen', 'arm', 'leftArm', 'rightArm', 'thigh', 'leftThigh', 'rightThigh', 'calf', 'leftCalf', 'rightCalf'] as $site) {
			$record[$site . 'Value'] = 0.0;
			$record[$site . 'Unit'] = 0;
		}
		return $values + $record;
	}

	/** @param list<MeasurePoint> $points */
	private static function flat(array $points): array {
		return array_map(static fn (MeasurePoint $p): string => $p->externalId . ' ' . $p->type . ' ' . $p->value . ' ' . $p->unit . ' ' . $p->measuredAt, $points);
	}

	public function testNothingToSetUp(): void {
		$provider = $this->provider([]);
		self::assertTrue($provider->isConfigured());
		self::assertTrue($provider->keepsPassword());
		self::assertSame('renpho', $provider->getId());
	}

	public function testSignInKeepsTheSessionAndThePassword(): void {
		$provider = $this->provider([
			['code' => 101, 'msg' => 'login success', 'data' => self::wrap(['login' => ['token' => 'TOKEN-1', 'id' => 4242, 'email' => 'me@example.org']])],
		]);

		$step = $provider->login('me@example.org', 'hünter"2');

		self::assertFalse($step->needsCode());
		self::assertSame(self::SESSION, $step->tokens->accessToken);
		self::assertSame(['email' => 'me@example.org', 'password' => 'hünter"2'], json_decode($step->tokens->refreshToken, true));
		self::assertSame('4242', $step->tokens->externalUserId);

		$request = $this->requests[0];
		self::assertSame('https://cloud.renpho.com/renpho-aggregation/user/login', $request['url']);
		// The servers choose the key from this header: without it they refuse everything.
		self::assertSame('6.6.0', $request['headers']['appVersion']);
		self::assertSame('android', $request['headers']['platform']);
		self::assertArrayNotHasKey('token', $request['headers']);
		self::assertSame('me@example.org', $request['payload']['login']['email']);
		self::assertSame('hünter"2', $request['payload']['login']['password']);
		self::assertSame([], $request['payload']['questionnaire']);
		self::assertContains('00001', $request['payload']['bindingList']['deviceTypes']);
	}

	public function testAWrongPasswordIsRefusedWithoutEchoingAnything(): void {
		$provider = $this->provider([['code' => 104, 'msg' => 'password of me@example.org is wrong']]);
		try {
			$provider->login('me@example.org', 'hunter2');
			self::fail('A refusal was expected');
		} catch (ProviderException $e) {
			self::assertSame(ProviderException::AUTH_REVOKED, $e->getCode());
			self::assertStringNotContainsString('example.org', $e->getMessage());
			self::assertStringNotContainsString('hunter2', $e->getMessage());
			self::assertStringContainsString('104', $e->getMessage());
		}
	}

	public function testSigningInAgainUsesWhatWasKept(): void {
		$provider = $this->provider([
			['code' => 101, 'data' => self::wrap(['login' => ['token' => 'TOKEN-2', 'id' => '4242']])],
		]);
		$tokens = $provider->refresh('{"email":"me@example.org","password":"hunter2"}');

		self::assertSame('{"token":"TOKEN-2","user":"4242"}', $tokens->accessToken);
		self::assertSame('hunter2', $this->requests[0]['payload']['login']['password']);
		self::assertSame(['email' => 'me@example.org', 'password' => 'hunter2'], json_decode($tokens->refreshToken, true));
	}

	public function testBodyMeasurementsAreReadPlaceByPlace(): void {
		$provider = $this->provider([[
			'code' => 101,
			'data' => self::wrap(['list' => [
				self::record(1795000000, ['waistValue' => 82.5, 'hipValue' => '97.25', 'whrValue' => 0.848, 'leftArmValue' => 31.0]),
				self::record(1794000000, ['waistValue' => 83.0, 'chestValue' => 40.1, 'chestUnit' => 1]),
				// Same record sent twice, and one without a time.
				self::record(1794000000, ['waistValue' => 83.0]),
				self::record(0, ['waistValue' => 90.0]),
			]]),
		]]);

		$result = $provider->fetchMeasures(self::SESSION, 0, []);

		self::assertSame([
			'girth:1795000000 girth_waist 82.5 cm 1795000000',
			'girth:1795000000 girth_hip 97.25 cm 1795000000',
			'girth:1795000000 girth_arm_left 31 cm 1795000000',
			'girth:1795000000 waist_hip_ratio 0.848 {ratio} 1795000000',
			'girth:1794000000 girth_waist 83 cm 1794000000',
		], self::flat($result->points));
		self::assertSame(0, $result->cursor);
		self::assertNull($result->rotatedTokens);

		$request = $this->requests[0];
		self::assertSame('https://cloud.renpho.com/RenphoHealth/renpho/girth/queryAllGirthsDataList', $request['url']);
		self::assertSame('TOKEN-1', $request['headers']['token']);
		self::assertSame('4242', $request['headers']['userId']);
		self::assertSame(['pageNum' => 1, 'pageSize' => 100], $request['payload']);

		// The log tells how many and which fields, never a value.
		$log = implode("\n", $this->logged);
		self::assertStringContainsString('2 records, 5 values, 1 values in another unit left out', $log);
		self::assertStringContainsString('waistValue', $log);
		self::assertStringNotContainsString('82.5', $log);
		self::assertStringNotContainsString('TOKEN-1', $log);
	}

	public function testALongListIsReadPageAfterPage(): void {
		$first = [];
		for ($i = 0; $i < 100; $i++) {
			$first[] = self::record(1795000000 - $i * 86400, ['waistValue' => 80.0 + $i / 10]);
		}
		$provider = $this->provider([
			['code' => 101, 'data' => self::wrap($first)],
			['code' => 101, 'data' => self::wrap([self::record(1700000000, ['waistValue' => 95.0])])],
		]);

		$result = $provider->fetchMeasures(self::SESSION, 0, []);

		self::assertCount(101, $result->points);
		self::assertSame(2, $this->requests[1]['payload']['pageNum']);
	}

	public function testMillisecondsAreUnderstood(): void {
		$provider = $this->provider([['code' => 101, 'data' => self::wrap([self::record(0, ['timeStamp' => 1795000000123, 'neckValue' => 38.0])])]]);
		self::assertSame(['girth:1795000000 girth_neck 38 cm 1795000000'], self::flat($provider->fetchMeasures(self::SESSION, 0, [])->points));
	}

	public function testAnEmptyAccountGivesNothing(): void {
		$provider = $this->provider([['code' => 101, 'msg' => 'success']]);
		self::assertSame([], $provider->fetchMeasures(self::SESSION, 0, [])->points);
	}

	public function testASessionEndedElsewhereIsToldApart(): void {
		foreach ([['code' => 403, 'msg' => 'token invalid'], new \RuntimeException('Forbidden', 403), new \RuntimeException('Unauthorized', 401)] as $answer) {
			try {
				$this->provider([$answer])->fetchMeasures(self::SESSION, 0, []);
				self::fail('The end of the session must be reported');
			} catch (ProviderException $e) {
				self::assertSame(ProviderException::SESSION_ENDED, $e->getCode());
			}
		}
	}

	public function testOtherFailuresAreNotTakenForAnEndedSession(): void {
		$cases = [
			[['code' => -114, 'message' => 'Decryption failed'], ProviderException::UNEXPECTED],
			[['code' => 429, 'msg' => 'slow down'], ProviderException::RATE_LIMITED],
			[new \RuntimeException('Connection timed out for https://cloud.renpho.com TOKEN-1', 0), ProviderException::UNEXPECTED],
			[['code' => 101, 'data' => 'not wrapped at all'], ProviderException::UNEXPECTED],
		];
		foreach ($cases as [$answer, $expected]) {
			try {
				$this->provider([$answer])->fetchMeasures(self::SESSION, 0, []);
				self::fail('A failure was expected');
			} catch (ProviderException $e) {
				self::assertSame($expected, $e->getCode());
				self::assertStringNotContainsString('TOKEN-1', $e->getMessage());
			}
		}
	}

	public function testAnAnswerInAnUnknownFormIsDescribedByItsFieldNames(): void {
		$provider = $this->provider([['code' => 101, 'data' => self::wrap(['total' => 3, 'rows' => [['waistValue' => 82.5]]])]]);
		self::assertSame([], $provider->fetchMeasures(self::SESSION, 0, [])->points);
		self::assertStringContainsString('unknown form: total, rows', implode("\n", $this->logged));
	}
}
