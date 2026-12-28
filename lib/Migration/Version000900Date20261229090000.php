<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * ft_requests: schon verarbeitete clientIds. Die Spalte ft_items.client_id reicht nicht,
 * weil zusammengeführte und an Groceries geschickte Artikel keine eigene Zeile haben.
 */
class Version000900Date20261229090000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('ft_requests')) {
			return null;
		}
		$t = $schema->createTable('ft_requests');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('client_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		// Antwort (JSON), falls es den Artikel hier nicht oder nicht mehr gibt
		$t->addColumn('response', Types::TEXT, ['notnull' => false]);
		$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['family_id', 'client_id'], 'ft_req_unique');
		return $schema;
	}
}
