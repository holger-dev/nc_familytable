<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use DateTimeImmutable;
use OCA\Familytable\Exception\ForbiddenException;
use OCA\Familytable\Exception\NotFoundException;
use OCA\Familytable\Exception\ValidationException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * Einkaufsliste mit Mengen und Teilmengen.
 *
 * Ein Artikel hat eine benötigte Menge (quantity) und optional eine Menge,
 * die schon da ist (haveQuantity). Eingekauft werden muss nur der Rest:
 * openQuantity = quantity - haveQuantity.
 *
 * Status: suggested (Vorschlag aus dem Wochenplan, „Haben wir das schon?“),
 * open (steht auf der Liste), done (abgehakt).
 */
class ShoppingService {
	public const STATUS_SUGGESTED = 'suggested';
	public const STATUS_OPEN = 'open';
	public const STATUS_DONE = 'done';

	public function __construct(
		private IDBConnection $db,
		private FamilyService $families,
		private UsageService $usage,
	) {
	}

	public function overview(array $family, string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->orderBy('created_at')->addOrderBy('id');
		$res = $qb->executeQuery();
		$items = [];
		$suggestions = [];
		$done = [];
		$isParent = $this->families->isParent($family, $uid);
		while ($row = $res->fetch()) {
			$item = $this->serialize($row, $uid, $isParent);
			match ($item['status']) {
				self::STATUS_SUGGESTED => $suggestions[] = $item,
				self::STATUS_DONE => $done[] = $item,
				default => $items[] = $item,
			};
		}
		$res->closeCursor();
		usort($done, fn ($a, $b) => strcmp((string)$b['doneAt'], (string)$a['doneAt']));
		$open = $this->families->isShoppingOpen($family);
		return [
			'deadline' => $family['shoppingDeadline'] === null ? null : $this->families->iso($family['shoppingDeadline'], $family),
			'open' => $open,
			'canAdd' => $open || $isParent,
			'canSetDeadline' => $isParent,
			'items' => array_merge($items, $done),
			'suggestions' => $suggestions,
			'counts' => [
				'open' => count($items),
				'done' => count($done),
				'suggestions' => count($suggestions),
				'badge' => count($items) + count($suggestions),
			],
		];
	}

	public function counts(array $family): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')->selectAlias($qb->func()->count('*'), 'cnt')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->groupBy('status');
		$res = $qb->executeQuery();
		$c = [self::STATUS_OPEN => 0, self::STATUS_DONE => 0, self::STATUS_SUGGESTED => 0];
		while ($row = $res->fetch()) {
			$c[$row['status']] = (int)$row['cnt'];
		}
		$res->closeCursor();
		return ['open' => $c['open'], 'done' => $c['done'], 'suggestions' => $c['suggested'], 'badge' => $c['open'] + $c['suggested']];
	}

	public function add(array $family, string $uid, array $data): array {
		if (!$this->families->isShoppingOpen($family) && !$this->families->isParent($family, $uid)) {
			throw new ForbiddenException('Der Einkaufstermin ist vorbei. Jetzt können nur noch Eltern etwas eintragen.');
		}
		$clientId = isset($data['clientId']) && is_string($data['clientId']) && $data['clientId'] !== '' ? mb_substr($data['clientId'], 0, 64) : null;
		if ($clientId !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from('ft_items')
				->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('client_id', $qb->createNamedParameter($clientId)));
			$res = $qb->executeQuery();
			$existing = $res->fetch();
			$res->closeCursor();
			if ($existing) {
				// Wiederholter Request aus einer Offline-Warteschlange
				return $this->get($family, $uid, (int)$existing['id']);
			}
		}
		$name = $this->cleanText($data['name'] ?? '', 255);
		$quantity = $this->number($data['quantity'] ?? null, 'Menge');
		$unit = $this->cleanUnit($data['unit'] ?? null);
		$have = $this->number($data['haveQuantity'] ?? null, 'Vorhandene Menge', true);
		$note = $this->optionalText($data['note'] ?? null, 255);

		// „1 l Milch“ in einem Feld: Menge und Einheit selbst herauslösen
		if ($quantity === null && $unit === null && ($data['parse'] ?? true) !== false) {
			$p = IngredientParser::parse($name);
			if ($p['quantity'] !== null) {
				$name = $p['name'];
				$quantity = $p['quantity'];
				$unit = $p['unit'];
				$note = $note ?? $p['note'];
			}
		}
		if ($name === '') {
			throw new ValidationException('Bitte einen Artikel eingeben');
		}
		$this->checkHave($quantity, $have);

		// Steht der Artikel schon offen auf der Liste? Dann zusammenführen statt doppelt eintragen.
		if (($data['merge'] ?? true) !== false) {
			$existing = $this->findOpenByName($family, $name);
			if ($existing !== null) {
				$exUnit = $existing['unit'] ?: null;
				$exQty = $existing['quantity'] === null ? null : (float)$existing['quantity'];
				if ($quantity !== null && $exQty !== null && mb_strtolower((string)$exUnit) === mb_strtolower((string)$unit)) {
					$qb = $this->db->getQueryBuilder();
					$qb->update('ft_items')
						->set('quantity', $qb->createNamedParameter($exQty + $quantity - ($have ?? 0.0)))
						->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)));
					$qb->executeStatement();
				} elseif ($quantity !== null && $exQty === null) {
					$qb = $this->db->getQueryBuilder();
					$qb->update('ft_items')
						->set('quantity', $qb->createNamedParameter($quantity))
						->set('unit', $qb->createNamedParameter($unit))
						->set('have_quantity', $qb->createNamedParameter($have))
						->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$existing['id'], IQueryBuilder::PARAM_INT)));
					$qb->executeStatement();
				}
				$this->usage->record($family['id'], $name, $quantity, $unit);
				$item = $this->get($family, $uid, (int)$existing['id']);
				$item['merged'] = true;
				return $item;
			}
		}

		$qb = $this->db->getQueryBuilder();
		$qb->insert('ft_items')->values([
			'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
			'name' => $qb->createNamedParameter($name),
			'quantity' => $qb->createNamedParameter($quantity),
			'unit' => $qb->createNamedParameter($unit),
			'have_quantity' => $qb->createNamedParameter($quantity === null ? null : $have),
			'note' => $qb->createNamedParameter($note),
			'status' => $qb->createNamedParameter(self::STATUS_OPEN),
			'uid' => $qb->createNamedParameter($uid),
			'created_at' => $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
			'client_id' => $qb->createNamedParameter($clientId),
		]);
		$qb->executeStatement();
		$id = $qb->getLastInsertId();
		$this->usage->record($family['id'], $name, $quantity, $unit);
		return $this->get($family, $uid, $id);
	}

	public function update(array $family, string $uid, int $itemId, array $data): array {
		$row = $this->row($family, $itemId);
		$isParent = $this->families->isParent($family, $uid);
		$editsDetails = array_intersect(array_keys($data), ['name', 'quantity', 'unit', 'haveQuantity', 'note']) !== [];
		if ($editsDetails && $row['status'] !== self::STATUS_SUGGESTED && !$this->families->isShoppingOpen($family) && !$isParent) {
			throw new ForbiddenException('Der Einkaufstermin ist vorbei. Jetzt können nur noch Eltern etwas ändern.');
		}
		$quantity = $row['quantity'] === null ? null : (float)$row['quantity'];
		$have = $row['have_quantity'] === null ? null : (float)$row['have_quantity'];

		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_items')->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		if (array_key_exists('name', $data)) {
			$name = $this->cleanText($data['name'], 255);
			if ($name === '') {
				throw new ValidationException('Bitte einen Artikel eingeben');
			}
			$qb->set('name', $qb->createNamedParameter($name));
		}
		if (array_key_exists('quantity', $data)) {
			$quantity = $this->number($data['quantity'], 'Menge');
			$qb->set('quantity', $qb->createNamedParameter($quantity));
		}
		if (array_key_exists('unit', $data)) {
			$qb->set('unit', $qb->createNamedParameter($this->cleanUnit($data['unit'])));
		}
		if (array_key_exists('haveQuantity', $data)) {
			$have = $this->number($data['haveQuantity'], 'Vorhandene Menge', true);
		}
		$enough = false;
		if (array_key_exists('quantity', $data) || array_key_exists('haveQuantity', $data)) {
			if ($quantity === null) {
				$have = null;
			}
			// Reicht das Vorhandene, ist der Artikel erledigt (bei Vorschlägen: fällt weg).
			$enough = $quantity !== null && $have !== null && $have >= $quantity - 1e-9;
			$qb->set('have_quantity', $qb->createNamedParameter($have));
		}
		if ($enough && $row['status'] === self::STATUS_SUGGESTED) {
			$this->deleteIds([$itemId]);
			return ['id' => $itemId, 'status' => 'removed', 'removed' => true];
		}
		if ($enough && !array_key_exists('done', $data)) {
			$data['done'] = true;
		}
		if (array_key_exists('note', $data)) {
			$qb->set('note', $qb->createNamedParameter($this->optionalText($data['note'], 255)));
		}
		if (array_key_exists('done', $data) && $row['status'] !== self::STATUS_SUGGESTED) {
			$done = filter_var($data['done'], FILTER_VALIDATE_BOOLEAN);
			$qb->set('status', $qb->createNamedParameter($done ? self::STATUS_DONE : self::STATUS_OPEN));
			$qb->set('done_uid', $qb->createNamedParameter($done ? $uid : null));
			$qb->set('done_at', $qb->createNamedParameter($done ? $this->families->now()->getTimestamp() : null, $done ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL));
		}
		$qb->executeStatement();
		if (array_key_exists('done', $data) && $row['status'] === self::STATUS_DONE && !filter_var($data['done'], FILTER_VALIDATE_BOOLEAN)) {
			// Wieder auf die Liste geholt = wieder gebraucht
			$this->usage->record($family['id'], (string)$row['name'], $quantity, $row['unit'] ?: null);
		}
		return $this->get($family, $uid, $itemId);
	}

	public function delete(array $family, string $uid, int $itemId): void {
		$row = $this->row($family, $itemId);
		if ($row['uid'] !== $uid && !$this->families->isParent($family, $uid) && $row['status'] !== self::STATUS_DONE) {
			throw new ForbiddenException('Nur eigene Artikel können gelöscht werden');
		}
		$this->deleteIds([$itemId]);
	}

	public function clearDone(array $family): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_DONE)));
		return $qb->executeStatement();
	}

	/**
	 * Vorschlag beantworten. Ohne haveQuantity: „Brauchen wir“ (alles auf die Liste).
	 * Mit haveQuantity: „Haben wir teilweise“ – nur der Rest kommt auf die Liste;
	 * reicht das Vorhandene, fällt der Vorschlag weg.
	 *
	 * @return array{item: ?array, removed: bool}
	 */
	public function accept(array $family, string $uid, int $itemId, mixed $haveQuantity = null): array {
		$row = $this->row($family, $itemId);
		if ($row['status'] !== self::STATUS_SUGGESTED) {
			throw new ValidationException('Das ist kein offener Vorschlag mehr');
		}
		$quantity = $row['quantity'] === null ? null : (float)$row['quantity'];
		$have = $this->number($haveQuantity, 'Vorhandene Menge', true);
		if ($quantity === null) {
			$have = null;
		}
		if ($quantity !== null && $have !== null && $have >= $quantity - 1e-9) {
			$this->deleteIds([$itemId]);
			return ['item' => null, 'removed' => true];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_items')
			->set('status', $qb->createNamedParameter(self::STATUS_OPEN))
			->set('have_quantity', $qb->createNamedParameter($have))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$this->usage->record($family['id'], (string)$row['name'], null, $row['unit'] ?: null);
		return ['item' => $this->get($family, $uid, $itemId), 'removed' => false];
	}

	public function dismiss(array $family, int $itemId): void {
		$row = $this->row($family, $itemId);
		if ($row['status'] !== self::STATUS_SUGGESTED) {
			throw new ValidationException('Das ist kein offener Vorschlag mehr');
		}
		$this->deleteIds([$itemId]);
	}

	public function acceptAll(array $family): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('name', 'unit')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_SUGGESTED)));
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$this->usage->record($family['id'], (string)$row['name'], null, $row['unit'] ?: null);
		}
		$res->closeCursor();

		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_items')
			->set('status', $qb->createNamedParameter(self::STATUS_OPEN))
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_SUGGESTED)));
		return $qb->executeStatement();
	}

	/** Einkaufstermin setzen (ISO 8601) oder mit null wieder ohne Frist öffnen */
	public function setDeadline(array $family, string $uid, mixed $deadline): array {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException('Nur Eltern können den Einkaufstermin setzen');
		}
		$ts = null;
		if ($deadline !== null && $deadline !== '') {
			try {
				$d = new DateTimeImmutable((string)$deadline, $this->families->timezone($family));
			} catch (Throwable) {
				throw new ValidationException('Ungültiger Zeitpunkt, erwartet ISO 8601, z. B. 2026-12-05T10:00');
			}
			$ts = $d->getTimestamp();
		}
		$this->families->setShoppingDeadline($family['id'], $ts);
		return $this->overview($this->families->find($family['id']), $uid);
	}

	/** Zutaten eines festgelegten Rezepts als Vorschläge eintragen */
	public function addSuggestions(array $family, string $uid, int $decisionId, array $ingredients, string $source): int {
		$count = 0;
		$now = $this->families->now()->getTimestamp();
		foreach ($ingredients as $line) {
			$p = IngredientParser::parse((string)$line);
			if ($p['name'] === '') {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ft_items')->values([
				'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
				'name' => $qb->createNamedParameter($p['name']),
				'quantity' => $qb->createNamedParameter($p['quantity']),
				'unit' => $qb->createNamedParameter($p['unit']),
				'note' => $qb->createNamedParameter($p['note']),
				'status' => $qb->createNamedParameter(self::STATUS_SUGGESTED),
				'decision_id' => $qb->createNamedParameter($decisionId, IQueryBuilder::PARAM_INT),
				'source' => $qb->createNamedParameter(mb_substr($source, 0, 255)),
				'uid' => $qb->createNamedParameter($uid),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
			$count++;
		}
		return $count;
	}

	/** Noch nicht bestätigte Vorschläge einer Festlegung entfernen */
	public function removeSuggestions(int $decisionId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_items')
			->where($qb->expr()->eq('decision_id', $qb->createNamedParameter($decisionId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_SUGGESTED)));
		$qb->executeStatement();
	}

	/** Schnelleingabe: gelernte und Katalog-Artikel, markiert, ob sie schon offen auf der Liste stehen */
	public function suggest(array $family, string $query, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_OPEN)));
		$res = $qb->executeQuery();
		$onList = [];
		while ($row = $res->fetch()) {
			$onList[Catalog::key((string)$row['name'])] ??= (int)$row['id'];
		}
		$res->closeCursor();
		return $this->usage->suggest($family['id'], $query, $limit, $onList);
	}

	public function usage(array $family, int $limit): array {
		return $this->usage->list($family, $limit);
	}

	public function forget(array $family, string $name): bool {
		return $this->usage->forget($family['id'], $name);
	}

	private function findOpenByName(array $family, string $name): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_OPEN)))
			->orderBy('id');
		$res = $qb->executeQuery();
		$key = Catalog::key($name);
		$found = null;
		while ($row = $res->fetch()) {
			if (Catalog::key((string)$row['name']) === $key) {
				$found = $row;
				break;
			}
		}
		$res->closeCursor();
		return $found;
	}

	public function get(array $family, string $uid, int $itemId): array {
		return $this->serialize($this->row($family, $itemId), $uid, $this->families->isParent($family, $uid));
	}

	private function row(array $family, int $itemId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_items')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		if (!$row) {
			throw new NotFoundException('Artikel nicht gefunden');
		}
		return $row;
	}

	private function deleteIds(array $ids): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_items')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}

	public function serialize(array $row, string $uid, bool $isParent): array {
		$quantity = $row['quantity'] === null ? null : round((float)$row['quantity'], 3);
		$have = $row['have_quantity'] === null ? null : round((float)$row['have_quantity'], 3);
		$open = $quantity === null ? null : max(0.0, round($quantity - ($have ?? 0.0), 3));
		$unit = $row['unit'] === null || $row['unit'] === '' ? null : (string)$row['unit'];
		$fmt = fn (?float $n) => $n === null ? null : trim(IngredientParser::formatNumber($n) . ' ' . ($unit ?? ''));
		$status = (string)$row['status'];
		$class = Catalog::classify((string)$row['name']);
		return [
			'id' => (int)$row['id'],
			'name' => (string)$row['name'],
			'icon' => $class['icon'],
			'category' => $class['category'],
			'quantity' => $quantity,
			'unit' => $unit,
			'haveQuantity' => $have,
			'openQuantity' => $open,
			'note' => $row['note'] === null || $row['note'] === '' ? null : (string)$row['note'],
			'status' => $status,
			'done' => $status === self::STATUS_DONE,
			'source' => $row['source'] ?: null,
			'decisionId' => $row['decision_id'] === null ? null : (int)$row['decision_id'],
			'createdBy' => (string)$row['uid'],
			'createdByDisplayName' => $this->families->displayName((string)$row['uid']),
			'createdAt' => (int)$row['created_at'],
			'doneBy' => $row['done_uid'] ?: null,
			'doneAt' => $row['done_at'] === null ? null : (int)$row['done_at'],
			'canDelete' => $isParent || $row['uid'] === $uid || $status === self::STATUS_DONE,
			// Fertige Anzeige, z. B. „0,5 l“ (offen) und „1 l“ (gebraucht)
			'display' => [
				'open' => $fmt($open),
				'quantity' => $fmt($quantity),
				'have' => $have !== null && $have > 0 ? $fmt($have) : null,
			],
		];
	}

	private function number(mixed $v, string $label, bool $allowZero = false): ?float {
		if ($v === null || $v === '') {
			return null;
		}
		if (is_string($v)) {
			$n = IngredientParser::toNumber($v);
			if ($n === null) {
				throw new ValidationException($label . ' ist keine Zahl');
			}
			$v = $n;
		}
		if (!is_int($v) && !is_float($v)) {
			throw new ValidationException($label . ' ist keine Zahl');
		}
		$v = (float)$v;
		if ($v < 0 || (!$allowZero && $v == 0.0) || $v > 1000000) {
			throw new ValidationException($label . ' ist ungültig');
		}
		return $v;
	}

	private function checkHave(?float $quantity, ?float $have): void {
		if ($quantity !== null && $have !== null && $have >= $quantity - 1e-9) {
			throw new ValidationException('Es ist schon genug da – dann muss es nicht auf die Liste');
		}
	}

	private function cleanText(mixed $v, int $max): string {
		return mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$v) ?? ''), 0, $max);
	}

	private function optionalText(mixed $v, int $max): ?string {
		$s = $this->cleanText($v ?? '', $max);
		return $s === '' ? null : $s;
	}

	private function cleanUnit(mixed $v): ?string {
		$s = $this->cleanText($v ?? '', 32);
		return $s === '' ? null : $s;
	}
}
