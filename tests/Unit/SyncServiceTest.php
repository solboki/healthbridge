<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Db\Connection;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Db\WorkoutMapper;
use OCA\HealthBridge\Db\Workout;
use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\WorkoutInfo;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\Garmin\GarminProvider;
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
	/** Stand-in for Renpho, when a test needs one. */
	private ?\OCA\HealthBridge\Provider\Renpho\RenphoProvider $renpho = null;
	private const NOW = 2_000_000;

	/** 15 June 2026: half past three at night, then two in the afternoon, in Paris. */
	private const NIGHT = 1781487000;
	private const AFTERNOON = 1781524800;

	private int $now = self::NOW;

	private WithingsProvider&MockObject $provider;
	private GarminProvider&MockObject $garmin;
	private ConnectionMapper&MockObject $connections;
	private MeasureMapper&MockObject $measures;
	private WorkoutMapper&MockObject $workouts;
	private LoggerInterface&MockObject $logger;
	private SyncService $service;

	protected function setUp(): void {
		$this->provider = $this->createMock(WithingsProvider::class);
		$this->provider->method('getId')->willReturn('withings');
		$this->garmin = $this->createMock(GarminProvider::class);
		$this->garmin->method('getId')->willReturn('garmin');
		$this->connections = $this->createMock(ConnectionMapper::class);
		$this->connections->method('update')->willReturnArgument(0);
		$this->connections->method('insert')->willReturnArgument(0);
		$this->measures = $this->createMock(MeasureMapper::class);
		$this->measures->method('transactional')->willReturnCallback(static fn (callable $fn) => $fn());
		$this->workouts = $this->createMock(WorkoutMapper::class);
		$this->workouts->method('insert')->willReturnArgument(0);
		$this->logger = $this->createMock(LoggerInterface::class);

		// Stand-in cipher: reversible and visibly different from the clear text.
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(static fn (string $v): string => 'enc(' . $v . ')');
		$crypto->method('decrypt')->willReturnCallback(static fn (string $v): string => substr($v, 4, -1));

		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$this->renpho = $this->createMock(\OCA\HealthBridge\Provider\Renpho\RenphoProvider::class);
		$this->renpho->method('getId')->willReturn('renpho');
		$userConfig = $this->createMock(\OCP\Config\IUserConfig::class);
		$userConfig->method('getValueString')->willReturn('Europe/Paris');

		$this->service = new SyncService(
			new ProviderRegistry($this->provider, $this->garmin, $this->renpho ?? new \OCA\HealthBridge\Provider\Renpho\RenphoProvider($this->createMock(\OCP\Http\Client\IClientService::class), $this->createMock(\Psr\Log\LoggerInterface::class))),
			$this->connections,
			$this->measures,
			$this->workouts,
			new TokenVault($crypto),
			$time,
			$this->logger,
			$userConfig,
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
		$connection->setScopes('user.metrics');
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
		$this->provider->expects(self::once())->method('fetchMeasures')->with('old-access', 500, ['user.metrics'])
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
		$this->measures->expects(self::once())->method('indexForProvider')->with('alice', 'withings')->willReturn([
			MeasureMapper::key('g2', 'weight') => ['value' => 75.0, 'measuredAt' => 2000],
			MeasureMapper::key('g3', 'weight') => ['value' => 71.0, 'measuredAt' => 3000],
		]);
		$this->measures->expects(self::once())->method('findByKey')
			->with('alice', 'withings', 'g2', 'weight')->willReturn($corrected);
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

	public function testAMeasureSentTwiceIsStoredOnce(): void {
		$connection = $this->connection(self::NOW + 3600);
		$this->provider->method('fetchMeasures')->willReturn(new FetchResult([
			new MeasurePoint('g1', 'weight', 72.4, 'kg', 1000),
			new MeasurePoint('g1', 'weight', 72.4, 'kg', 1000),
		], 900));
		$this->measures->method('indexForProvider')->willReturn([]);
		$this->measures->expects(self::once())->method('insert')->willReturnArgument(0);

		self::assertSame(1, $this->service->sync($connection));
	}

	/**
	 * 0.2.0 failed on the first day without intense activity: Nextcloud only
	 * writes the fields it believes were changed.
	 */
	public function testWorkoutsAreAddedOnceAndRenamedWhenTheyChange(): void {
		$connection = $this->connection(self::NOW + 3600);
		$connection->setProvider('garmin');
		$this->garmin->method('fetchMeasures')->willReturn(new FetchResult([], 1, null, [
			new WorkoutInfo('workout:1', 'running', 'Tour du lac', 1000),
			new WorkoutInfo('workout:1', 'running', 'Tour du lac', 1000),
			new WorkoutInfo('workout:2', 'cycling', 'New name', 2000),
			new WorkoutInfo('workout:3', 'yoga', null, 3000),
		]));
		$this->measures->method('indexForProvider')->willReturn([]);

		$renamed = new Workout();
		$renamed->setSport('cycling');
		$renamed->setName('Old name');
		$renamed->setStartedAt(2000);
		$same = new Workout();
		$same->setSport('yoga');
		$same->setStartedAt(3000);
		$this->workouts->expects(self::once())->method('findByExternalIds')
			->with('alice', 'garmin', ['workout:1', 'workout:1', 'workout:2', 'workout:3'])
			->willReturn(['workout:2' => $renamed, 'workout:3' => $same]);
		$this->workouts->expects(self::once())->method('insert')
			->with(self::callback(static fn (Workout $w): bool => $w->getUserId() === 'alice' && $w->getProvider() === 'garmin'
				&& $w->getExternalId() === 'workout:1' && $w->getSport() === 'running' && $w->getName() === 'Tour du lac'
				&& $w->getStartedAt() === 1000 && $w->getImportedAt() === self::NOW));
		$this->workouts->expects(self::once())->method('update')
			->with(self::callback(static fn (Workout $w): bool => $w === $renamed && $w->getName() === 'New name'));

		$this->service->sync($connection);
	}

	public function testAValueOfZeroIsReallyWritten(): void {
		$connection = $this->connection(self::NOW + 3600);
		$this->provider->method('fetchMeasures')->willReturn(new FetchResult([
			new MeasurePoint('activity:1970-01-01', 'activity_intense_duration', 0.0, 's', 0),
		], 900));
		$this->measures->method('indexForProvider')->willReturn([]);
		$this->measures->expects(self::once())->method('insert')
			->with(self::callback(static function (Measure $m): bool {
				$written = array_keys($m->getUpdatedFields());
				sort($written);
				return $written === ['externalId', 'importedAt', 'measuredAt', 'provider', 'type', 'unit', 'userId', 'value']
					&& $m->getValue() === 0.0 && $m->getMeasuredAt() === 0;
			}))
			->willReturnArgument(0);

		self::assertSame(1, $this->service->sync($connection));
	}

	public function testASessionRenewedWhileFetchingIsSavedEvenWhenTheFetchFails(): void {
		$connection = $this->connection(self::NOW + 3600);
		$connection->setProvider('garmin');

		$this->garmin->expects(self::exactly(2))->method('fetchMeasures')->willReturnCallback(
			static function (string $token) {
				if ($token === 'old-access') {
					return new FetchResult([], 7, new TokenSet('session-2', 'none', 4102444800));
				}
				$failure = new ProviderException('Garmin: too many requests', ProviderException::RATE_LIMITED);
				$failure->rotatedTokens = new TokenSet('session-3', 'none', 4102444800);
				throw $failure;
			},
		);
		$this->measures->method('indexForProvider')->willReturn([]);

		$this->service->sync($connection);
		self::assertSame('enc(session-2)', $connection->getAccessToken());
		self::assertSame(7, $connection->getSyncCursor());

		try {
			$this->service->sync($connection);
			self::fail('An exception was expected');
		} catch (ProviderException) {
			self::assertSame('enc(session-3)', $connection->getAccessToken());
			self::assertSame('rate_limited', $connection->getLastStatus());
			self::assertSame(7, $connection->getSyncCursor());
		}
	}

	public function testNewRightsRestartTheImportFromTheBeginning(): void {
		$existing = $this->connection(self::NOW + 3600);
		$this->connections->method('findForUser')->willReturn($existing);

		$this->service->saveConnection('alice', 'withings', new TokenSet('a', 'r', 123, 'user.metrics'));
		self::assertSame(500, $existing->getSyncCursor());

		$this->service->saveConnection('alice', 'withings', new TokenSet('a', 'r', 123, 'user.activity,user.metrics'));
		self::assertSame(0, $existing->getSyncCursor());
		self::assertSame('user.activity,user.metrics', $existing->getScopes());
	}

	public function testScopeList(): void {
		self::assertSame(['user.activity', 'user.metrics'], SyncService::scopeList('user.metrics, user.activity user.metrics'));
		self::assertSame([], SyncService::scopeList(null));
	}

	public function testExpiredTokenIsRefreshedAndRotated(): void {
		$connection = $this->connection(self::NOW - 10);
		$this->provider->expects(self::once())->method('refresh')->with('old-refresh')
			->willReturn(new TokenSet('new-access', 'new-refresh', self::NOW + 10800));
		$this->provider->expects(self::once())->method('fetchMeasures')->with('new-access', 500, ['user.metrics'])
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

	private function renphoConnection(string $status = 'ok'): Connection {
		$connection = new Connection();
		$connection->setUserId('alice');
		$connection->setProvider('renpho');
		$connection->setAccessToken('enc(old-session)');
		$connection->setRefreshToken('enc(kept-sign-in)');
		$connection->setExpiresAt(4102444800);
		$connection->setSyncCursor(0);
		$connection->setLastStatus($status);
		return $connection;
	}

	public function testASessionEndedElsewhereWaitsForTheNight(): void {
		$this->now = self::AFTERNOON;
		$connection = $this->renphoConnection();
		$this->renpho->expects(self::once())->method('fetchMeasures')
			->willThrowException(new ProviderException('ended', ProviderException::SESSION_ENDED));
		// Signing in again now would sign the user out of the app in the middle of the day.
		$this->renpho->expects(self::never())->method('refresh');
		$this->logger->expects(self::never())->method('warning');

		self::assertSame(0, $this->service->sync($connection));
		self::assertSame('paused', $connection->getLastStatus());
		// Nothing more is asked until the night.
		self::assertSame(0, $this->service->sync($connection));
	}

	public function testAtNightTheSessionIsOpenedAgainAndTheFetchRepeated(): void {
		$this->now = self::NIGHT;
		$connection = $this->renphoConnection('paused');
		$calls = [];
		$this->renpho->expects(self::exactly(2))->method('fetchMeasures')->willReturnCallback(
			static function (string $token) use (&$calls): FetchResult {
				$calls[] = $token;
				if ($token === 'old-session') {
					throw new ProviderException('ended', ProviderException::SESSION_ENDED);
				}
				return new FetchResult([new MeasurePoint('girth:1000', 'girth_waist', 82.5, 'cm', 1000)], 0);
			},
		);
		$this->renpho->expects(self::once())->method('refresh')->with('kept-sign-in')
			->willReturn(new TokenSet('new-session', 'kept-sign-in', 4102444800));
		$this->measures->method('indexForProvider')->willReturn([]);
		$this->measures->expects(self::once())->method('insert')->willReturnArgument(0);

		self::assertSame(1, $this->service->sync($connection));
		self::assertSame(['old-session', 'new-session'], $calls);
		self::assertSame('enc(new-session)', $connection->getAccessToken());
		self::assertSame('ok', $connection->getLastStatus());
	}

	public function testOnRequestTheSessionIsOpenedAgainAtAnyHour(): void {
		$this->now = self::AFTERNOON;
		$connection = $this->renphoConnection('paused');
		$this->renpho->method('fetchMeasures')->willReturnCallback(
			static fn (string $token): FetchResult => $token === 'old-session'
				? throw new ProviderException('ended', ProviderException::SESSION_ENDED)
				: new FetchResult([], 0),
		);
		$this->renpho->expects(self::once())->method('refresh')->willReturn(new TokenSet('new-session', 'kept-sign-in', 4102444800));
		$this->measures->method('indexForProvider')->willReturn([]);

		self::assertSame(0, $this->service->sync($connection, true));
		self::assertSame('ok', $connection->getLastStatus());
	}

	public function testAPasswordRefusedAtNightAsksTheUserToSignInAgain(): void {
		$this->now = self::NIGHT;
		$connection = $this->renphoConnection();
		$this->renpho->method('fetchMeasures')->willThrowException(new ProviderException('ended', ProviderException::SESSION_ENDED));
		$this->renpho->expects(self::once())->method('refresh')
			->willThrowException(new ProviderException('refused', ProviderException::AUTH_REVOKED));

		try {
			$this->service->sync($connection);
			self::fail('The refusal must be reported');
		} catch (ProviderException $e) {
			self::assertSame(ProviderException::AUTH_REVOKED, $e->getCode());
		}
		self::assertSame('reconnect', $connection->getLastStatus());
	}

	public function testASessionThatEndsAgainRightAwayIsNotOpenedAThirdTime(): void {
		$this->now = self::NIGHT;
		$connection = $this->renphoConnection();
		$this->renpho->expects(self::exactly(2))->method('fetchMeasures')
			->willThrowException(new ProviderException('ended', ProviderException::SESSION_ENDED));
		$this->renpho->expects(self::once())->method('refresh')->willReturn(new TokenSet('new-session', 'kept-sign-in', 4102444800));

		$this->expectException(ProviderException::class);
		$this->service->sync($connection);
	}
}
