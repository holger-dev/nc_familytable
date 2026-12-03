<?php

declare(strict_types=1);

namespace OCA\Familientisch\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Grundschema von Familientisch.
 * Datumswerte als Text (Y-m-d), Zeitpunkte als Unix-Zeit, keine Booleans (Oracle).
 */
class Version000200Date20261203080000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('ft_families')) {
			$t = $schema->createTable('ft_families');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('group_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('parents', Types::TEXT, ['notnull' => false]);
			$t->addColumn('meals', Types::TEXT, ['notnull' => false]);
			$t->addColumn('vote_weekday', Types::SMALLINT, ['notnull' => true, 'default' => 5]);
			$t->addColumn('vote_time', Types::STRING, ['notnull' => true, 'length' => 5, 'default' => '18:00']);
			$t->addColumn('timezone', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => 'Europe/Berlin']);
			$t->addColumn('shopping_deadline', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('cookbook_uid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('cookbook_folder', Types::STRING, ['notnull' => false, 'length' => 512]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['group_id'], 'ft_fam_group');
		}

		if (!$schema->hasTable('ft_proposals')) {
			$t = $schema->createTable('ft_proposals');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('meal', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('recipe_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['family_id', 'day'], 'ft_prop_fam_day');
		}

		if (!$schema->hasTable('ft_votes')) {
			$t = $schema->createTable('ft_votes');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('proposal_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['proposal_id', 'uid'], 'ft_vote_unique');
		}

		if (!$schema->hasTable('ft_decisions')) {
			$t = $schema->createTable('ft_decisions');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('meal', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('proposal_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('recipe_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['family_id', 'day', 'meal'], 'ft_dec_slot');
		}

		if (!$schema->hasTable('ft_items')) {
			$t = $schema->createTable('ft_items');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('quantity', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('unit', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('have_quantity', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 255]);
			// suggested = Vorschlag aus dem Wochenplan, open = auf der Liste, done = abgehakt
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'open']);
			$t->addColumn('decision_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('source', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('done_uid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('done_at', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['family_id', 'status'], 'ft_item_fam_status');
			$t->addIndex(['decision_id'], 'ft_item_decision');
		}

		return $schema;
	}
}
