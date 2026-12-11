<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.8.0: Mehrere Gerichte pro Mahlzeit (z. B. Klöße und Rotkraut) und
 * freie Gerichte ohne Rezept als Erinnerung auf der Einkaufsliste.
 */
class Version000800Date20261211170000 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		$t = $schema->getTable('ft_decisions');
		if ($t->hasIndex('ft_dec_slot')) {
			$t->dropIndex('ft_dec_slot');
			$changed = true;
		}
		if (!$t->hasIndex('ft_dec_fam_day')) {
			$t->addIndex(['family_id', 'day', 'meal'], 'ft_dec_fam_day');
			$changed = true;
		}

		$t = $schema->getTable('ft_items');
		if (!$t->hasColumn('is_dish')) {
			// Erinnerung an ein Gericht ohne Rezept („TK-Pizza“), Zutaten ergänzt man selbst
			$t->addColumn('is_dish', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}

	/**
	 * Bisher kamen freie Gerichte nie auf die Einkaufsliste. Bestehende gelten als
	 * abgeglichen, sonst tauchten nach dem Update alte Gerichte als Vorschläge auf.
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_decisions')
			->set('synced_at', 'created_at')
			->where($qb->expr()->isNull('synced_at'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('recipe_id'),
				$qb->expr()->eq('recipe_id', $qb->createNamedParameter('', IQueryBuilder::PARAM_STR)),
			));
		$qb->executeStatement();
	}
}
