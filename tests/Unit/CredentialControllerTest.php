<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Controller\CredentialController;
use OCA\HealthBridge\Db\Connection;
use OCA\HealthBridge\Model\LoginStep;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\Garmin\GarminProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Provider\Withings\WithingsProvider;
use OCA\HealthBridge\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\ISession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CredentialControllerTest extends TestCase {
	/** Stand-in for Renpho, when a test needs one. */
	private ?\OCA\HealthBridge\Provider\Renpho\RenphoProvider $renpho = null;
	private GarminProvider&MockObject $garmin;
	private SyncService&MockObject $sync;
	private LoggerInterface&MockObject $logger;
	/** @var array<string, string> what the session holds */
	private array $stored = [];
	private int $now = 1_000_000;

	private function controller(?string $userId = 'alice'): CredentialController {
		$this->garmin = $this->createMock(GarminProvider::class);
		$this->garmin->method('getId')->willReturn('garmin');
		$this->garmin->method('isConfigured')->willReturn(true);
		$withings = $this->createMock(WithingsProvider::class);
		$withings->method('getId')->willReturn('withings');
		$this->sync = $this->createMock(SyncService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$session = $this->createMock(ISession::class);
		$session->method('set')->willReturnCallback(function (string $key, $value): void {
			$this->stored[$key] = $value;
		});
		$session->method('get')->willReturnCallback(fn (string $key) => $this->stored[$key] ?? null);
		$session->method('remove')->willReturnCallback(function (string $key): void {
			unset($this->stored[$key]);
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		return new CredentialController(
			$this->createMock(IRequest::class), $userId, new ProviderRegistry($withings, $this->garmin, $this->renpho ?? new \OCA\HealthBridge\Provider\Renpho\RenphoProvider($this->createMock(\OCP\Http\Client\IClientService::class), $this->createMock(\Psr\Log\LoggerInterface::class))),
			$this->sync, $session, $time, $this->logger,
		);
	}

	public function testSignInWithVerificationCode(): void {
		$controller = $this->controller();
		$tokens = new TokenSet('SESSION', 'none', 4102444800);
		$this->garmin->expects(self::once())->method('login')->with('me@example.org', 'hunter2')
			->willReturn(new LoginStep(null, '{"cookies":"abc"}'));
		$this->garmin->expects(self::once())->method('completeLogin')->with('{"cookies":"abc"}', '123456')->willReturn($tokens);
		$this->sync->expects(self::once())->method('saveConnection')->with('alice', 'garmin', $tokens)->willReturn(new Connection());
		$this->sync->expects(self::once())->method('sync');

		self::assertSame(['status' => 'needs_code'], $controller->login('garmin', ' me@example.org ', 'hunter2')->getData());
		self::assertSame(['status' => 'connected'], $controller->code('garmin', ' 123 456 ')->getData());
		// A pending sign-in is answered once.
		self::assertSame(['status' => 'expired'], $controller->code('garmin', '123456')->getData());
	}

	public function testALateCodeIsRefused(): void {
		$controller = $this->controller();
		$this->garmin->method('login')->willReturn(new LoginStep(null, '{"cookies":"abc"}'));
		$this->garmin->expects(self::never())->method('completeLogin');

		$controller->login('garmin', 'me@example.org', 'hunter2');
		$this->now += 601;
		self::assertSame(['status' => 'expired'], $controller->code('garmin', '123456')->getData());
	}

	public function testACodeWithoutPendingSignInIsRefused(): void {
		$controller = $this->controller();
		$this->garmin->expects(self::never())->method('completeLogin');
		self::assertSame(['status' => 'expired'], $controller->code('garmin', '123456')->getData());
	}

	public function testOnlySourcesThatSignInHereAreAccepted(): void {
		$controller = $this->controller();
		self::assertSame(['status' => 'not_configured'], $controller->login('withings', 'a@b.c', 'pw')->getData());
		self::assertSame(['status' => 'not_configured'], $controller->login('unknown', 'a@b.c', 'pw')->getData());
		self::assertSame(['status' => 'not_configured'], $this->controller(null)->login('garmin', 'a@b.c', 'pw')->getData());
	}

	public function testFailuresAreReportedWithoutSecrets(): void {
		$cases = [
			[new ProviderException('Garmin: refused', ProviderException::AUTH_REVOKED), 'refused'],
			[new ProviderException('Garmin: blocked', ProviderException::RATE_LIMITED), 'blocked'],
			[new ProviderException('Garmin gateway: wrong secret', ProviderException::NOT_CONFIGURED), 'not_configured'],
			[new \RuntimeException('something with hunter2 in it'), 'error'],
		];
		foreach ($cases as [$failure, $expected]) {
			$controller = $this->controller();
			$this->garmin->method('login')->willThrowException($failure);
			$this->logger->expects(self::once())->method('warning')->with(
				self::anything(),
				self::callback(static fn (array $context): bool => !str_contains(json_encode($context), 'hunter2')),
			);
			self::assertSame(['status' => $expected], $controller->login('garmin', 'me@example.org', 'hunter2')->getData());
		}
	}

	public function testEmptyFieldsNeverReachTheGateway(): void {
		$controller = $this->controller();
		$this->garmin->expects(self::never())->method('login');
		self::assertSame(['status' => 'refused'], $controller->login('garmin', '  ', 'pw')->getData());
		self::assertSame(['status' => 'refused'], $controller->login('garmin', 'a@b.c', '')->getData());
	}
}
