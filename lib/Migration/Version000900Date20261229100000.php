<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Planen ohne Abstimmung, pro Familie abschaltbar. Bestehende Familien stimmen weiter ab. */
class Version000900Date20261229100000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('ft_families');
		if ($t->hasColumn('voting')) {
			return null;
		}
		$t->addColumn('voting', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
		return $schema;
	}
}
