<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20261125000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('healthbridge_conn')) {
			$table = $schema->createTable('healthbridge_conn');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('provider', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('external_user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			// Both tokens are stored encrypted (see Service\TokenVault).
			$table->addColumn('access_token', Types::TEXT, ['notnull' => false]);
			$table->addColumn('refresh_token', Types::TEXT, ['notnull' => false]);
			$table->addColumn('expires_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('scopes', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('sync_cursor', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('last_sync', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('last_status', Types::STRING, ['notnull' => false, 'length' => 255]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'provider'], 'hb_conn_user_prov');
		}

		if (!$schema->hasTable('healthbridge_measures')) {
			$table = $schema->createTable('healthbridge_measures');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('provider', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('external_id', Types::STRING, ['notnull' => true, 'length' => 128]);
			$table->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('value', Types::FLOAT, ['notnull' => true]);
			$table->addColumn('unit', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('measured_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('imported_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['user_id', 'provider', 'external_id', 'type'], 'hb_meas_unique');
			$table->addIndex(['user_id', 'type', 'measured_at'], 'hb_meas_lookup');
		}

		return $schema;
	}
}
