<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Version 0.6.0 keeps the sport and the name of a workout. Its figures stay
 * in healthbridge_measures, under the same external id.
 */
class Version000600Date20261128000000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('healthbridge_workouts')) {
			$table = $schema->createTable('healthbridge_workouts');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('provider', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('external_id', Types::STRING, ['notnull' => true, 'length' => 128]);
			$table->addColumn('sport', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('started_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('imported_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'provider', 'external_id'], 'hb_work_unique');
			$table->addIndex(['user_id', 'started_at'], 'hb_work_lookup');
		}

		return $schema;
	}

	/**
	 * The workouts already imported have no sport and no name yet: read the
	 * Garmin history again. Nothing is deleted.
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$query = $this->db->getQueryBuilder();
		$query->update('healthbridge_conn')
			->set('sync_cursor', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('provider', $query->createNamedParameter('garmin')));
		if ($query->executeStatement() > 0) {
			$output->info('Health Bridge: the Garmin history will be read again to add the sport and the name of the workouts.');
		}
	}
}
