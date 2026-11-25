<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use OCA\HealthBridge\Db\Connection;
use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\Measure;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\IProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Throwable;

class SyncService {
	/** Refresh the access token when it has less than five minutes left. */
	private const EXPIRY_MARGIN = 300;

	public function __construct(
		private ProviderRegistry $registry,
		private ConnectionMapper $connections,
		private MeasureMapper $measures,
		private TokenVault $vault,
		private ITimeFactory $time,
		private LoggerInterface $logger,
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
		$this->vault->store($connection, $tokens);
		$connection->setLastStatus('connected');
		return $isNew ? $this->connections->insert($connection) : $this->connections->update($connection);
	}

	/**
	 * Fetch the new measures of one connection.
	 *
	 * @return int number of measures added or corrected
	 * @throws ProviderException
	 */
	public function sync(Connection $connection): int {
		$provider = $this->registry->get($connection->getProvider());
		if ($provider === null) {
			throw new ProviderException('Unknown provider', ProviderException::NOT_CONFIGURED);
		}

		try {
			$accessToken = $this->validAccessToken($provider, $connection);
			$result = $provider->fetchMeasures($accessToken, $connection->getSyncCursor());
			$changed = 0;
			foreach ($result->points as $point) {
				$existing = $this->measures->findByKey(
					$connection->getUserId(), $connection->getProvider(), $point->externalId, $point->type,
				);
				if ($existing === null) {
					$measure = new Measure();
					$measure->setUserId($connection->getUserId());
					$measure->setProvider($connection->getProvider());
					$measure->setExternalId($point->externalId);
					$measure->setType($point->type);
					$measure->setValue($point->value);
					$measure->setUnit($point->unit);
					$measure->setMeasuredAt($point->measuredAt);
					$measure->setImportedAt($this->time->getTime());
					$this->measures->insert($measure);
					$changed++;
				} elseif ($existing->getValue() !== $point->value || $existing->getMeasuredAt() !== $point->measuredAt) {
					// The user corrected the measure on the provider side.
					$existing->setValue($point->value);
					$existing->setMeasuredAt($point->measuredAt);
					$this->measures->update($existing);
					$changed++;
				}
			}
			$connection->setSyncCursor($result->cursor);
			$connection->setLastSync($this->time->getTime());
			$connection->setLastStatus('ok');
			$this->connections->update($connection);
			return $changed;
		} catch (ProviderException $e) {
			$this->recordFailure($connection, $e);
			throw $e;
		} catch (Throwable $e) {
			$wrapped = new ProviderException('Synchronization failed (' . $e::class . ')', ProviderException::UNEXPECTED);
			$this->recordFailure($connection, $wrapped);
			throw $wrapped;
		}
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
