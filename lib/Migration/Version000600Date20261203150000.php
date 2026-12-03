<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.6.0: Kühlschrank-Anzeige absichern – PIN, „nur anzeigen“ und Spitznamen.
 */
class Version000600Date20261203150000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		$t = $schema->getTable('ft_families');
		if (!$t->hasColumn('display_pin')) {
			$t->addColumn('display_pin', Types::STRING, ['notnull' => false, 'length' => 255]);
			$changed = true;
		}
		if (!$t->hasColumn('display_readonly')) {
			$t->addColumn('display_readonly', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$changed = true;
		}

		$t = $schema->getTable('ft_members');
		if (!$t->hasColumn('nickname')) {
			$t->addColumn('nickname', Types::STRING, ['notnull' => false, 'length' => 64]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
