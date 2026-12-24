<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use OCA\Familytable\Exception\ForbiddenException;
use OCA\Familytable\Exception\NotFoundException;
use OCA\Familytable\Exception\ValidationException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Mehrere Einkaufslisten pro Familie, z. B. eine pro Geschäft.
 *
 * Die Hauptliste („Einkaufsliste“, id 0) gibt es immer; in der Datenbank ist das
 * list_id = null. Weitere Listen können Kategorien bekommen: Artikel dieser
 * Kategorien landen dann von selbst dort (Zahnpasta → Drogerie). Eine Liste
 * kann mit einer Liste der App Groceries verknüpft sein; ihre Artikel werden
 * dann dorthin geschickt.
 */
class ListService {
	public const MAIN = 0;
	public const MAIN_NAME = 'Einkaufsliste';
	private const MAX_LISTS = 12;

	public function __construct(
		private IDBConnection $db,
		private FamilyService $families,
		private GroceriesService $groceries,
		private IL10N $l,
	) {
	}

	/** @return list<array> Hauptliste zuerst, dann nach Position */
	public function all(array $family): array {
		$out = [$this->mainList()];
		foreach ($this->rows($family) as $row) {
			$out[] = $this->serialize($row);
		}
		return $out;
	}

	public function mainList(): array {
		return ['id' => self::MAIN, 'name' => self::MAIN_NAME, 'icon' => '🛒', 'isMain' => true, 'categories' => [], 'position' => -1, 'groceries' => null];
	}

	/** @return array<int, array> id => Zeile */
	private function rows(array $family): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_lists')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->orderBy('position')->addOrderBy('id');
		$res = $qb->executeQuery();
		$rows = [];
		while ($row = $res->fetch()) {
			$rows[(int)$row['id']] = $row;
		}
		$res->closeCursor();
		return $rows;
	}

	public function row(array $family, int $id): array {
		$rows = $this->rows($family);
		if (!isset($rows[$id])) {
			throw new NotFoundException($this->l->t('Liste nicht gefunden'));
		}
		return $rows[$id];
	}

	public function get(array $family, int $id): array {
		return $id === self::MAIN ? $this->mainList() : $this->serialize($this->row($family, $id));
	}

	/**
	 * Auf welche Liste kommt ein Artikel?
	 * - Zahl: genau diese Liste (0 = Hauptliste)
	 * - "auto": Liste, deren Kategorien passen, sonst die Hauptliste
	 * - nicht angegeben: Hauptliste (so verhalten sich Apps, die keine Listen kennen)
	 */
	public function resolve(array $family, mixed $listId, string $category): array {
		if ($listId === null || $listId === '') {
			return $this->mainList();
		}
		if ($listId === 'auto') {
			foreach ($this->rows($family) as $row) {
				if (in_array($category, $this->categories($row), true)) {
					return $this->serialize($row);
				}
			}
			return $this->mainList();
		}
		if (!is_numeric($listId)) {
			throw new ValidationException($this->l->t('Ungültige Liste'));
		}
		return $this->get($family, (int)$listId);
	}

	public function create(array $family, string $uid, array $data): array {
		$this->requireParent($family, $uid);
		if (count($this->rows($family)) >= self::MAX_LISTS) {
			throw new ValidationException($this->l->t('Mehr als %s Listen gehen nicht', [self::MAX_LISTS]));
		}
		$name = $this->name($data['name'] ?? '');
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('position'))->from('ft_lists')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$pos = (int)$res->fetchOne() + 1;
		$res->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->insert('ft_lists')->values([
			'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
			'name' => $qb->createNamedParameter($name),
			'icon' => $qb->createNamedParameter($this->icon($data['icon'] ?? null)),
			'categories' => $qb->createNamedParameter(json_encode($this->cleanCategories($data['categories'] ?? []))),
			'position' => $qb->createNamedParameter($pos, IQueryBuilder::PARAM_INT),
			'created_at' => $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
		$id = $qb->getLastInsertId();
		if (array_key_exists('groceriesListId', $data)) {
			$this->link($family, $uid, $id, $data['groceriesListId']);
		}
		return $this->get($family, $id);
	}

	public function update(array $family, string $uid, int $id, array $data): array {
		$this->requireParent($family, $uid);
		if ($id === self::MAIN) {
			throw new ValidationException($this->l->t('Die Hauptliste lässt sich nicht ändern'));
		}
		$this->row($family, $id);
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_lists')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$any = false;
		if (array_key_exists('name', $data)) {
			$qb->set('name', $qb->createNamedParameter($this->name($data['name'])));
			$any = true;
		}
		if (array_key_exists('icon', $data)) {
			$qb->set('icon', $qb->createNamedParameter($this->icon($data['icon'])));
			$any = true;
		}
		if (array_key_exists('categories', $data)) {
			$qb->set('categories', $qb->createNamedParameter(json_encode($this->cleanCategories($data['categories']))));
			$any = true;
		}
		if (array_key_exists('position', $data) && is_numeric($data['position'])) {
			$qb->set('position', $qb->createNamedParameter((int)$data['position'], IQueryBuilder::PARAM_INT));
			$any = true;
		}
		if ($any) {
			$qb->executeStatement();
		}
		if (array_key_exists('groceriesListId', $data)) {
			$this->link($family, $uid, $id, $data['groceriesListId']);
		}
		return $this->get($family, $id);
	}

	/** Liste löschen; ihre Artikel wandern auf die Hauptliste */
	public function delete(array $family, string $uid, int $id): void {
		$this->requireParent($family, $uid);
		if ($id === self::MAIN) {
			throw new ValidationException($this->l->t('Die Hauptliste lässt sich nicht löschen'));
		}
		$this->row($family, $id);
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_items')->set('list_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('list_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_lists')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Liste mit einer Groceries-Liste verknüpfen (oder mit null lösen). Die Person muss dort schreiben dürfen. */
	private function link(array $family, string $uid, int $id, mixed $groceriesListId): void {
		$gid = null;
		if ($groceriesListId !== null && $groceriesListId !== '') {
			if (!is_numeric($groceriesListId)) {
				throw new ValidationException($this->l->t('Ungültige Groceries-Liste'));
			}
			$gid = (int)$groceriesListId;
			if ($this->groceries->listName($uid, $gid) === null) {
				throw new ValidationException($this->l->t('Diese Groceries-Liste gibt es nicht oder du darfst dort nichts eintragen'));
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_lists')
			->set('groceries_list_id', $qb->createNamedParameter($gid, $gid === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->set('groceries_uid', $qb->createNamedParameter($gid === null ? null : $uid))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function serialize(array $row): array {
		$gid = $row['groceries_list_id'] === null ? null : (int)$row['groceries_list_id'];
		$guid = $row['groceries_uid'] ?: null;
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'icon' => $row['icon'] ?: null,
			'isMain' => false,
			'categories' => $this->categories($row),
			'position' => (int)$row['position'],
			'groceries' => $gid === null ? null : [
				'listId' => $gid,
				'name' => $guid === null ? null : $this->groceries->listName($guid, $gid),
				'linkedBy' => $guid,
				'available' => $guid !== null && $this->groceries->available($guid),
			],
		];
	}

	private function categories(array $row): array {
		$c = json_decode((string)($row['categories'] ?? '[]'), true);
		return is_array($c) ? array_values(array_filter($c, 'is_string')) : [];
	}

	private function cleanCategories(mixed $v): array {
		if (!is_array($v)) {
			throw new ValidationException($this->l->t('Kategorien müssen eine Liste sein'));
		}
		$valid = array_keys(Catalog::CATEGORIES);
		return array_values(array_unique(array_filter(array_map('strval', $v), fn ($c) => in_array($c, $valid, true))));
	}

	private function name(mixed $v): string {
		$s = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v) ?? ''), 0, 64);
		if ($s === '') {
			throw new ValidationException($this->l->t('Bitte einen Namen für die Liste eingeben'));
		}
		return $s;
	}

	private function icon(mixed $v): ?string {
		$s = mb_substr(trim((string)($v ?? '')), 0, 8);
		return $s === '' ? null : $s;
	}

	private function requireParent(array $family, string $uid): void {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException($this->l->t('Nur Eltern können Einkaufslisten verwalten'));
		}
	}
}
