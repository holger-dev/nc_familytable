<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.7.0: Öffentliche Kühlschrank-Anzeige entfernt. Link-Token, PIN-Hash und
 * „nur anzeigen“ werden gelöscht. Die Spitznamen (ft_members.nickname) bleiben.
 */
class Version000700Date20261203170000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('ft_families');
		$changed = false;
		if ($t->hasIndex('ft_fam_display')) {
			$t->dropIndex('ft_fam_display');
			$changed = true;
		}
		foreach (['display_token', 'display_pin', 'display_readonly'] as $col) {
			if ($t->hasColumn($col)) {
				$t->dropColumn($col);
				$changed = true;
			}
		}
		return $changed ? $schema : null;
	}
}
