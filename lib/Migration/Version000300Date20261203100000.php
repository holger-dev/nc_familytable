<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * ft_usage: Was eine Familie wie oft und zuletzt eingetragen hat.
 * Grundlage für die lernende Schnelleingabe auf der Einkaufsliste.
 */
class Version000300Date20261203100000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('ft_usage')) {
			return null;
		}
		$t = $schema->createTable('ft_usage');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('name_key', Types::STRING, ['notnull' => true, 'length' => 191]);
		$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
		$t->addColumn('quantity', Types::FLOAT, ['notnull' => false]);
		$t->addColumn('unit', Types::STRING, ['notnull' => false, 'length' => 32]);
		$t->addColumn('use_count', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
		$t->addColumn('last_used', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['family_id', 'name_key'], 'ft_usage_key');
		return $schema;
	}
}
