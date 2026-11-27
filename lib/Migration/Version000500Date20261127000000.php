<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Version 0.5.0 reads more from Garmin: stress, energy reserve, heart rate
 * variability, workouts. The days already imported do not have these values,
 * so the import of the history starts over. Nothing is deleted: a day read
 * again updates its existing values and adds the new ones.
 */
class Version000500Date20261127000000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$query = $this->db->getQueryBuilder();
		$query->update('healthbridge_conn')
			->set('sync_cursor', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('provider', $query->createNamedParameter('garmin')));
		$restarted = $query->executeStatement();
		if ($restarted > 0) {
			$output->info('Health Bridge: the Garmin history will be read again to add the new kinds of measures.');
		}
	}
}
