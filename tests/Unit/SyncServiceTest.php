<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Db\Connection;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Provider\Withings\WithingsProvider;
use OCA\HealthBridge\Service\SyncService;
use OCA\HealthBridge\Service\TokenVault;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SyncServiceTest extends TestCase {
	private const NOW = 2_000_000;

	private WithingsProvider&MockObject $provider;
	private ConnectionMapper&MockObject $connections;
	private MeasureMapper&MockObject $measures;
	private LoggerInterface&MockObject $logger;
	private SyncService $service;

	protected function setUp(): void {
		$this->provider = $this->createMock(WithingsProvider::class);
		$this->provider->method('getId')->willReturn('withings');
		$this->connections = $this->createMock(ConnectionMapper::class);
		$this->connections->method('update')->willReturnArgument(0);
		$this->connections->method('insert')->willReturnArgument(0);
		$this->measures = $this->createMock(MeasureMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		// Stand-in cipher: reversible and visibly different from the clear text.
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $v): string => 'enc(' . $v . ')');
		$crypto->method('decrypt')->willReturnCallback(static fn (string $v): string => substr($v, 4, -1));

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		$this->service = new SyncService(
			new ProviderRegistry($this->provider),
			$this->connections,
			$this->measures,
			new TokenVault($crypto),
			$time,
			$this->logger,
		);
	}

	private function connection(int $expiresAt): Connection {
		$connection = new Connection();
		$connection->setUserId('alice');
		$connection->setProvider('withings');
		$connection->setAccessToken('enc(old-access)');
		$connection->setRefreshToken('enc(old-refresh)');
		$connection->setExpiresAt($expiresAt);
		$connection->setSyncCursor(500);
		return $connection;
	}

	public function testTokensAreStoredEncrypted(): void {
		$this->connections->method('findForUser')->willReturn(null);
		$connection = $this->service->saveConnection('alice', 'withings', new TokenSet('clear-access', 'clear-refresh', 123, 'user.metrics', '42'));

		self::assertSame('enc(clear-access)', $connection->getAccessToken());
		self::assertSame('enc(clear-refresh)', $connection->getRefreshToken());
		self::assertSame('alice', $connection->getUserId());
		self::assertSame('42', $connection->getExternalUserId());
	}

	public function testSyncInsertsNewAndCorrectsChangedMeasures(): void {
		$connection = $this->connection(self::NOW + 3600);
		$this->provider->expects(self::never())->method('refresh');
		$this->provider->expects(self::once())->method('fetchMeasures')->with('old-access', 500)
			->willReturn(new FetchResult([
				new MeasurePoint('g1', 'weight', 72.4, 'kg', 1000),
				new MeasurePoint('g2', 'weight', 71.9, 'kg', 2000),
				new MeasurePoint('g3', 'weight', 71.0, 'kg', 3000),
			], 900));

		$corrected = new Measure();
		$corrected->setValue(75.0);
		$corrected->setMeasuredAt(2000);
		$unchanged = new Measure();
		$unchanged->setValue(71.0);
		$unchanged->setMeasuredAt(3000);
		$this->measures->method('findByKey')->willReturnMap([
			['alice', 'withings', 'g1', 'weight', null],
			['alice', 'withings', 'g2', 'weight', $corrected],
			['alice', 'withings', 'g3', 'weight', $unchanged],
		]);
		$this->measures->expects(self::once())->method('insert')
			->with(self::callback(static fn (Measure $m): bool => $m->getUserId() === 'alice' && $m->getValue() === 72.4 && $m->getExternalId() === 'g1'))
			->willReturnArgument(0);
		$this->measures->expects(self::once())->method('update')->with($corrected)->willReturnArgument(0);

		self::assertSame(2, $this->service->sync($connection));
		self::assertSame(71.9, $corrected->getValue());
		self::assertSame(900, $connection->getSyncCursor());
		self::assertSame(self::NOW, $connection->getLastSync());
		self::assertSame('ok', $connection->getLastStatus());
	}

	public function testExpiredTokenIsRefreshedAndRotated(): void {
		$connection = $this->connection(self::NOW - 10);
		$this->provider->expects(self::once())->method('refresh')->with('old-refresh')
			->willReturn(new TokenSet('new-access', 'new-refresh', self::NOW + 10800));
		$this->provider->expects(self::once())->method('fetchMeasures')->with('new-access', 500)
			->willReturn(new FetchResult([], 500));

		$this->service->sync($connection);

		self::assertSame('enc(new-access)', $connection->getAccessToken());
		self::assertSame('enc(new-refresh)', $connection->getRefreshToken());
		self::assertSame(self::NOW + 10800, $connection->getExpiresAt());
	}

	public function testRevokedAccessIsRecordedAndKeepsCursor(): void {
		$connection = $this->connection(self::NOW + 3600);
		$this->provider->method('fetchMeasures')
			->willThrowException(new ProviderException('refused', ProviderException::AUTH_REVOKED));
		$this->logger->expects(self::once())->method('warning');

		try {
			$this->service->sync($connection);
			self::fail('An exception was expected');
		} catch (ProviderException) {
			self::assertSame('reconnect', $connection->getLastStatus());
			self::assertSame(500, $connection->getSyncCursor());
		}
	}
}
