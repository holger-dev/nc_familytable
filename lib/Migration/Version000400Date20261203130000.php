<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.4.0: Einkaufstag, Link für die Kühlschrank-Anzeige und Abgleich
 * Wochenplan → Einkaufsliste (synced_at je Festlegung).
 */
class Version000400Date20261203130000 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		$t = $schema->getTable('ft_families');
		if (!$t->hasColumn('shopping_weekday')) {
			$t->addColumn('shopping_weekday', Types::SMALLINT, ['notnull' => false]);
			$changed = true;
		}
		if (!$t->hasColumn('shopping_time')) {
			$t->addColumn('shopping_time', Types::STRING, ['notnull' => false, 'length' => 5]);
			$changed = true;
		}
		if (!$t->hasColumn('display_token')) {
			$t->addColumn('display_token', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addIndex(['display_token'], 'ft_fam_display');
			$changed = true;
		}

		$t = $schema->getTable('ft_decisions');
		if (!$t->hasColumn('synced_at')) {
			$t->addColumn('synced_at', Types::BIGINT, ['notnull' => false]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	/**
	 * Bis 0.3 kamen die Zutaten schon beim Festlegen auf die Liste.
	 * Diese Festlegungen gelten als abgeglichen, sonst kämen ihre Zutaten doppelt.
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_decisions')
			->set('synced_at', 'created_at')
			->where($qb->expr()->isNull('synced_at'));
		$qb->executeStatement();
	}
}
