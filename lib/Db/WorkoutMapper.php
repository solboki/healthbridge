<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Every query is bound to one user: there is no way to read the workouts
 * of several accounts at once.
 *
 * @template-extends QBMapper<Workout>
 */
class WorkoutMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'healthbridge_workouts', Workout::class);
	}

	/**
	 * @param list<string> $externalIds
	 * @return array<string, Workout> external id => workout
	 */
	public function findByExternalIds(string $userId, string $provider, array $externalIds): array {
		$found = [];
		foreach (array_chunk(array_values(array_unique($externalIds)), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->eq('provider', $qb->createNamedParameter($provider)))
				->andWhere($qb->expr()->in('external_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			foreach ($this->findEntities($qb) as $workout) {
				$found[$workout->getExternalId()] = $workout;
			}
		}
		return $found;
	}

	/**
	 * @return list<Workout>
	 */
	public function findForUser(
		string $userId,
		?int $from = null,
		?int $to = null,
		int $limit = 500,
		int $offset = 0,
		bool $newestFirst = false,
	): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		if ($from !== null) {
			$qb->andWhere($qb->expr()->gte('started_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)));
		}
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lte('started_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)));
		}
		$order = $newestFirst ? 'DESC' : 'ASC';
		$qb->orderBy('started_at', $order)
			->addOrderBy('id', $order)
			->setMaxResults($limit)
			->setFirstResult($offset);
		return $this->findEntities($qb);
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
