<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Db\Connection;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Db\Workout;
use OCA\HealthBridge\Db\WorkoutMapper;
use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Model\WorkoutInfo;
use OCA\HealthBridge\Provider\IProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Config\IUserConfig;
use OCP\DB\Exception as DbException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

class SyncService {
	/** Refresh the access token when it has less than five minutes left. */
	private const EXPIRY_MARGIN = 300;

	/**
	 * A session ended by a sign-in elsewhere is opened again between these
	 * hours only, in the time zone of the user: signing in again signs the
	 * app of the brand out, which must not happen while the user holds it.
	 */
	private const NIGHT_FROM = 2;
	private const NIGHT_TO = 5;

	public function __construct(
		private ProviderRegistry $registry,
		private ConnectionMapper $connections,
		private MeasureMapper $measures,
		private WorkoutMapper $workouts,
		private TokenVault $vault,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private IUserConfig $userConfig,
	) {
	}

	/**
	 * Create or replace the connection of a user after a successful OAuth2 grant.
	 */
	public function saveConnection(string $userId, string $providerId, TokenSet $tokens): Connection {
		$connection = $this->connections->findForUser($userId, $providerId);
		$isNew = $connection === null;
		if ($connection === null) {
			$connection = new Connection();
			$connection->setUserId($userId);
			$connection->setProvider($providerId);
			$connection->setCreatedAt($this->time->getTime());
			$connection->setSyncCursor(0);
			$connection->setLastSync(0);
		}
		if (!$isNew && $tokens->scopes !== '' && self::scopeList($tokens->scopes) !== self::scopeList($connection->getScopes())) {
			// The user granted different rights: data that was out of reach
			// may now be readable, so import the full history again.
			// Measures already stored are recognized and left alone.
			$connection->setSyncCursor(0);
		}
		$this->vault->store($connection, $tokens);
		$connection->setLastStatus('connected');
		return $isNew ? $this->connections->insert($connection) : $this->connections->update($connection);
	}

	/**
	 * Fetch the new measures of one connection.
	 *
	 * @param bool $onRequest true when the user asked for it: a session ended
	 *                        elsewhere is then opened again at once
	 * @return int number of measures added or corrected
	 * @throws ProviderException
	 */
	public function sync(Connection $connection, bool $onRequest = false): int {
		$provider = $this->registry->get($connection->getProvider());
		if ($provider === null) {
			throw new ProviderException('Unknown provider', ProviderException::NOT_CONFIGURED);
		}

		try {
			$mayReopen = $onRequest || $this->isNight($connection->getUserId());
			if ($connection->getLastStatus() === 'paused' && !$mayReopen) {
				// The session is known to be over: asking again changes nothing.
				return 0;
			}
			$accessToken = $this->validAccessToken($provider, $connection);
			$scopes = self::scopeList($connection->getScopes());
			try {
				$result = $provider->fetchMeasures($accessToken, $connection->getSyncCursor(), $scopes);
			} catch (ProviderException $e) {
				if ($e->getCode() !== ProviderException::SESSION_ENDED) {
					throw $e;
				}
				if (!$mayReopen) {
					$connection->setLastStatus('paused');
					$this->connections->update($connection);
					return 0;
				}
				$tokens = $provider->refresh($this->vault->refreshToken($connection));
				$this->vault->store($connection, $tokens);
				$this->connections->update($connection);
				$accessToken = $tokens->accessToken;
				try {
					$result = $provider->fetchMeasures($accessToken, $connection->getSyncCursor(), $scopes);
				} catch (ProviderException $again) {
					// Do not sign in a third time: something else is wrong.
					throw $again->getCode() === ProviderException::SESSION_ENDED
						? new ProviderException('The session ended again right after the sign-in', ProviderException::UNEXPECTED)
						: $again;
				}
			}
			$this->keepRotatedTokens($connection, $result->rotatedTokens, $accessToken);
			$changed = $this->storeFetched($connection->getUserId(), $connection->getProvider(), $result);
			$connection->setSyncCursor($result->cursor);
			$connection->setLastSync($this->time->getTime());
			$connection->setLastStatus('ok');
			$this->connections->update($connection);
			return $changed;
		} catch (ProviderException $e) {
			$this->keepRotatedTokens($connection, $e->rotatedTokens, null);
			$this->recordFailure($connection, $e);
			throw $e;
		} catch (Throwable $e) {
			// The message of a database error may quote stored values: keep
			// only the class and, for the database, the kind of failure.
			$detail = $e::class . ($e instanceof DbException ? ', database reason ' . ($e->getReason() ?? 'unknown') : '');
			$wrapped = new ProviderException('Synchronization failed (' . $detail . ')', ProviderException::UNEXPECTED);
			$this->recordFailure($connection, $wrapped);
			throw $wrapped;
		}
	}

	/**
	 * A provider that renews the session while fetching hands the new one
	 * back. Save it at once: losing it would force the user to sign in again.
	 */
	private function keepRotatedTokens(Connection $connection, ?TokenSet $tokens, #[SensitiveParameter] ?string $current): void {
		if ($tokens === null || $tokens->accessToken === $current) {
			return;
		}
		try {
			$this->vault->store($connection, $tokens);
			$this->connections->update($connection);
		} catch (Throwable) {
			// The fetch itself is reported by the caller.
		}
	}

	/**
	 * Store what a source gave, all of it or none of it. A source is a
	 * provider or a file the user sent.
	 *
	 * @return int number of measures added or corrected
	 */
	public function storeFetched(string $userId, string $sourceId, FetchResult $result): int {
		return $this->measures->transactional(function () use ($userId, $sourceId, $result): int {
			$this->storeWorkouts($userId, $sourceId, $result->workouts);
			return $this->store($userId, $sourceId, $result->points);
		});
	}

	/**
	 * @param list<MeasurePoint> $points
	 * @return int number of measures added or corrected
	 */
	private function store(string $userId, string $providerId, array $points): int {
		$known = $this->measures->indexForProvider($userId, $providerId);
		$changed = 0;
		foreach ($points as $point) {
			$key = MeasureMapper::key($point->externalId, $point->type);
			$stored = $known[$key] ?? null;
			if ($stored === null) {
				$measure = new Measure();
				$measure->setUserId($userId);
				$measure->setProvider($providerId);
				$measure->setExternalId($point->externalId);
				$measure->setType($point->type);
				$measure->setValue($point->value);
				$measure->setUnit($point->unit);
				$measure->setMeasuredAt($point->measuredAt);
				$measure->setImportedAt($this->time->getTime());
				$this->measures->insert($measure);
				$changed++;
			} elseif ($stored['value'] !== $point->value || $stored['measuredAt'] !== $point->measuredAt) {
				// Corrected on the provider side, or a daily total that grew.
				$existing = $this->measures->findByKey($userId, $providerId, $point->externalId, $point->type);
				if ($existing === null) {
					continue;
				}
				$existing->setValue($point->value);
				$existing->setMeasuredAt($point->measuredAt);
				$this->measures->update($existing);
				$changed++;
			} else {
				continue;
			}
			// A provider may send the same measure twice in one answer.
			$known[$key] = ['value' => $point->value, 'measuredAt' => $point->measuredAt];
		}
		return $changed;
	}

	/**
	 * Sport and name of the workouts. A workout renamed at the provider is renamed here.
	 *
	 * @param list<WorkoutInfo> $workouts
	 */
	private function storeWorkouts(string $userId, string $providerId, array $workouts): void {
		if ($workouts === []) {
			return;
		}
		$known = $this->workouts->findByExternalIds($userId, $providerId, array_map(static fn (WorkoutInfo $w): string => $w->externalId, $workouts));
		foreach ($workouts as $info) {
			$stored = $known[$info->externalId] ?? null;
			if ($stored === null) {
				$stored = new Workout();
				$stored->setUserId($userId);
				$stored->setProvider($providerId);
				$stored->setExternalId($info->externalId);
				$stored->setSport($info->sport);
				$stored->setName($info->name);
				$stored->setStartedAt($info->startedAt);
				$stored->setImportedAt($this->time->getTime());
				// A provider may send the same workout twice in one answer.
				$known[$info->externalId] = $this->workouts->insert($stored);
			} elseif ($stored->getSport() !== $info->sport || $stored->getName() !== $info->name || $stored->getStartedAt() !== $info->startedAt) {
				$stored->setSport($info->sport);
				$stored->setName($info->name);
				$stored->setStartedAt($info->startedAt);
				$this->workouts->update($stored);
			}
		}
	}

	/**
	 * @return list<string> sorted, so that two lists can be compared
	 */
	public static function scopeList(?string $scopes): array {
		$list = preg_split('/[\s,]+/', (string)$scopes, -1, PREG_SPLIT_NO_EMPTY);
		$list = array_values(array_unique($list === false ? [] : $list));
		sort($list);
		return $list;
	}

	/**
	 * @throws ProviderException
	 */
	private function validAccessToken(IProvider $provider, Connection $connection): string {
		if ($connection->getExpiresAt() - self::EXPIRY_MARGIN > $this->time->getTime()) {
			return $this->vault->accessToken($connection);
		}
		$tokens = $provider->refresh($this->vault->refreshToken($connection));
		// The refresh token rotates: persist the new pair before doing anything else.
		$this->vault->store($connection, $tokens);
		$this->connections->update($connection);
		return $tokens->accessToken;
	}

	private function isNight(string $userId): bool {
		try {
			$zone = new DateTimeZone($this->userConfig->getValueString($userId, 'core', 'timezone', 'UTC'));
		} catch (Throwable) {
			$zone = new DateTimeZone('UTC');
		}
		$hour = (int)(new DateTimeImmutable('@' . $this->time->getTime()))->setTimezone($zone)->format('G');
		return $hour >= self::NIGHT_FROM && $hour < self::NIGHT_TO;
	}

	private function recordFailure(Connection $connection, ProviderException $e): void {
		$status = match ($e->getCode()) {
			ProviderException::AUTH_REVOKED => 'reconnect',
			ProviderException::RATE_LIMITED => 'rate_limited',
			default => 'error',
		};
		try {
			$connection->setLastStatus($status);
			$this->connections->update($connection);
		} catch (Throwable) {
			// Nothing more can be done here.
		}
		// The message of a ProviderException never contains tokens or measures.
		$this->logger->warning('Health Bridge: {provider} sync failed for {user}: {message}', [
			'app' => 'healthbridge',
			'provider' => $connection->getProvider(),
			'user' => $connection->getUserId(),
			'message' => $e->getMessage(),
		]);
	}
}
