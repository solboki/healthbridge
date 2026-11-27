<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Every query of this mapper is scoped to one user id. There is on purpose
 * no method that reads measures across users.
 *
 * @extends QBMapper<Measure>
 */
class MeasureMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'healthbridge_measures', Measure::class);
	}

	public function findByKey(string $userId, string $provider, string $externalId, string $type): ?Measure {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('provider', $qb->createNamedParameter($provider)))
			->andWhere($qb->expr()->eq('external_id', $qb->createNamedParameter($externalId)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * @return list<Measure>
	 */
	public function findForUser(
		string $userId,
		?string $type = null,
		?int $from = null,
		?int $to = null,
		int $limit = 500,
		int $offset = 0,
	): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		if ($type !== null) {
			$qb->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)));
		}
		if ($from !== null) {
			$qb->andWhere($qb->expr()->gte('measured_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)));
		}
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lte('measured_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)));
		}
		$qb->orderBy('measured_at', 'ASC')
			->addOrderBy('id', 'ASC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		return $this->findEntities($qb);
	}

	/**
	 * @return array<string, int> number of measures per type
	 */
	public function countByType(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('type')
			->selectAlias($qb->func()->count('id'), 'total')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->groupBy('type');
		$result = $qb->executeQuery();
		$counts = [];
		while ($row = $result->fetch()) {
			$counts[(string)$row['type']] = (int)$row['total'];
		}
		$result->closeCursor();
		ksort($counts);
		return $counts;
	}

	/**
	 * What the user holds for each type: how many readings, over which
	 * period, and the most recent value.
	 *
	 * @return array<string, array{count: int, first: int, last: int, value: float, unit: string}>
	 */
	public function summaryByType(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('type')
			->selectAlias($qb->func()->count('id'), 'total')
			->selectAlias($qb->func()->min('measured_at'), 'first_at')
			->selectAlias($qb->func()->max('measured_at'), 'last_at')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->groupBy('type');
		$result = $qb->executeQuery();
		$summary = [];
		while ($row = $result->fetch()) {
			$summary[(string)$row['type']] = [
				'count' => (int)$row['total'],
				'first' => (int)$row['first_at'],
				'last' => (int)$row['last_at'],
				'value' => 0.0,
				'unit' => '',
			];
		}
		$result->closeCursor();

		foreach (array_keys($summary) as $type) {
			$latest = $this->findLatest($userId, $type);
			if ($latest !== null) {
				$summary[$type]['value'] = $latest->getValue();
				$summary[$type]['unit'] = $latest->getUnit();
			}
		}
		ksort($summary);
		return $summary;
	}

	private function findLatest(string $userId, string $type): ?Measure {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)))
			->orderBy('measured_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults(1);
		$found = $this->findEntities($qb);
		return $found[0] ?? null;
	}

	public function deleteForUser(string $userId, ?string $provider = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		if ($provider !== null) {
			$qb->andWhere($qb->expr()->eq('provider', $qb->createNamedParameter($provider)));
		}
		return $qb->executeStatement();
	}
}
