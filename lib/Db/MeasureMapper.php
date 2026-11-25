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
