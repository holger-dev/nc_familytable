<?php

declare(strict_types=1);

namespace OCA\Familientisch\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * client_id für Artikel: Apps mit Offline-Warteschlange schicken eine UUID mit,
 * damit wiederholte Requests keine Duplikate erzeugen.
 */
class Version000200Date20261203090000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('ft_items');
		if (!$t->hasColumn('client_id')) {
			$t->addColumn('client_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addIndex(['family_id', 'client_id'], 'ft_item_client');
			return $schema;
		}
		return null;
	}
}
