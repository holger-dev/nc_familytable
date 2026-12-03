<?php

declare(strict_types=1);

namespace OCA\Familytable\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.5.0: Mitglieder werden in Familytable selbst verwaltet (ft_members).
 * Die Nextcloud-Gruppe ist nur noch optional und dient als Quelle zum Übernehmen.
 * Bestehende Familien bekommen ihre Gruppenmitglieder als Mitglieder.
 */
class Version000500Date20261203140000 extends SimpleMigrationStep {

	public function __construct(
		private IDBConnection $db,
		private IGroupManager $groupManager,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		$fam = $schema->getTable('ft_families');
		if ($fam->getColumn('group_id')->getNotnull()) {
			$fam->getColumn('group_id')->setNotnull(false);
			$changed = true;
		}

		if (!$schema->hasTable('ft_members')) {
			$t = $schema->createTable('ft_members');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('family_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['family_id', 'uid'], 'ft_member_unique');
			$t->addIndex(['uid'], 'ft_member_uid');
			$changed = true;
		}
		return $changed ? $schema : null;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'group_id', 'owner_uid')->from('ft_families');
		$res = $qb->executeQuery();
		$families = $res->fetchAll();
		$res->closeCursor();

		foreach ($families as $f) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('uid')->from('ft_members')->where($qb->expr()->eq('family_id', $qb->createNamedParameter((int)$f['id'], IQueryBuilder::PARAM_INT)));
			$res = $qb->executeQuery();
			$have = array_map('strval', $res->fetchAll(\PDO::FETCH_COLUMN));
			$res->closeCursor();

			$uids = [(string)$f['owner_uid']];
			$group = $f['group_id'] ? $this->groupManager->get((string)$f['group_id']) : null;
			if ($group !== null) {
				foreach ($group->getUsers() as $user) {
					$uids[] = $user->getUID();
				}
			}
			foreach (array_diff(array_unique($uids), $have) as $uid) {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('ft_members')->values([
					'family_id' => $qb->createNamedParameter((int)$f['id'], IQueryBuilder::PARAM_INT),
					'uid' => $qb->createNamedParameter($uid),
					'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				]);
				$qb->executeStatement();
			}
		}
	}
}
