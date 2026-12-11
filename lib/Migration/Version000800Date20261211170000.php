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
 * 0.8.0: Mehrere Gerichte pro Mahlzeit (z. B. Klöße und Rotkraut),
 * freie Gerichte ohne Rezept als Erinnerung auf der Einkaufsliste und
 * mehrere Einkaufslisten (pro Geschäft), optional mit Groceries verknüpft.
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
		if (!$t->hasColumn('list_id')) {
			// null = Hauptliste („Einkaufsliste“)
			$t->addColumn('list_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addIndex(['list_id'], 'ft_item_list');
			$changed = true;
		}

		if (!$schema->hasTable('ft_lists')) {
			$t = $schema->createTable('ft_lists');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('icon', Types::STRING, ['notnull' => false, 'length' => 16]);
			// Kategorien (JSON-Liste), deren Artikel von selbst auf diese Liste kommen
			$t->addColumn('categories', Types::TEXT, ['notnull' => false]);
			$t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			// Verknüpfte Liste in der Nextcloud-App Groceries (Artikel werden dorthin geschickt)
			$t->addColumn('groceries_list_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('groceries_uid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['family_id'], 'ft_list_fam');
			$changed = true;
		}

		if (!$schema->hasTable('ft_forwards')) {
			// Was an Groceries geschickt wurde, um es bei aufgehobenen Gerichten dort wieder zu entfernen
			$t = $schema->createTable('ft_forwards');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('decision_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('groceries_list_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['decision_id', 'groceries_list_id'], 'ft_fwd_unique');
			$t->addIndex(['family_id'], 'ft_fwd_fam');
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
