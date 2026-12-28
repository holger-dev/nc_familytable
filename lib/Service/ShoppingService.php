<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use DateTimeImmutable;
use OCA\Familytable\Exception\ForbiddenException;
use OCA\Familytable\Exception\NotFoundException;
use OCA\Familytable\Exception\ValidationException;
use OCP\DB\Exception as DbException;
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
	/** So lange werden clientIds gemerkt (30 Tage) */
	private const REMEMBER_REQUESTS = 30 * 86400;
	private const MAIN_LIST_ID = ListService::MAIN;
	private const WEEKDAYS_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

	public function __construct(
		private IDBConnection $db,
		private FamilyService $families,
		private UsageService $usage,
		private CookbookService $cookbook,
		private ListService $lists,
		private GroceriesService $groceries,
	) {
	}

	/**
	 * @param ?int $listId nur Artikel dieser Liste (0 = Hauptliste); null = alle Listen.
	 *                     Vorschläge aus dem Wochenplan gelten für alle Listen.
	 */
	public function overview(array $family, string $uid, ?int $listId = null): array {
		// Doppelte aus älteren Versionen oder gleichzeitigen Eingaben aufräumen
		$this->dedupe($family);
		$lists = $this->lists->all($family);
		if ($listId !== null && !in_array($listId, array_column($lists, 'id'), true)) {
			throw new NotFoundException('Liste nicht gefunden');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->orderBy('created_at')->addOrderBy('id');
		$res = $qb->executeQuery();
		$items = [];
		$suggestions = [];
		$done = [];
		$openPerList = [];
		$isParent = $this->families->isParent($family, $uid);
		while ($row = $res->fetch()) {
			$item = $this->serialize($row, $uid, $isParent);
			if ($item['status'] === self::STATUS_OPEN) {
				$openPerList[$item['listId']] = ($openPerList[$item['listId']] ?? 0) + 1;
			}
			if ($listId !== null && $item['status'] !== self::STATUS_SUGGESTED && $item['listId'] !== $listId) {
				continue;
			}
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
			'planSync' => $this->syncStatus($family),
			'listId' => $listId,
			'lists' => array_map(fn ($l) => $l + ['openCount' => $openPerList[$l['id']] ?? 0], $lists),
			'groceriesAvailable' => $this->groceries->available($uid),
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

	/** Artikel eintragen. Ein Request mit schon verarbeiteter clientId ändert nichts mehr. */
	public function add(array $family, string $uid, array $data): array {
		$clientId = isset($data['clientId']) && is_string($data['clientId']) && $data['clientId'] !== '' ? mb_substr($data['clientId'], 0, 64) : null;
		if ($clientId === null) {
			return $this->addItem($family, $uid, $data, null);
		}
		$this->db->beginTransaction();
		try {
			// Der eindeutige Index lässt auch bei gleichzeitigen Wiederholungen nur einen Request durch
			$this->rememberRequest($family, $clientId);
			$item = $this->addItem($family, $uid, $data, $clientId);
			$qb = $this->db->getQueryBuilder();
			$qb->update('ft_requests')
				->set('response', $qb->createNamedParameter(json_encode($item, JSON_THROW_ON_ERROR)))
				->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('client_id', $qb->createNamedParameter($clientId)));
			$qb->executeStatement();
			$this->db->commit();
			return $item;
		} catch (DbException $e) {
			$this->db->rollBack();
			$previous = $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION ? $this->previousResponse($family, $uid, $clientId) : null;
			if ($previous === null) {
				throw $e;
			}
			return $previous;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function rememberRequest(array $family, string $clientId): void {
		$now = $this->families->now()->getTimestamp();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_requests')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($now - self::REMEMBER_REQUESTS, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ft_requests')->values([
			'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
			'client_id' => $qb->createNamedParameter($clientId),
			'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	/** Antwort auf einen schon verarbeiteten Request: der Artikel, wie er jetzt ist, sonst die damalige Antwort */
	private function previousResponse(array $family, string $uid, string $clientId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('response')->from('ft_requests')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('client_id', $qb->createNamedParameter($clientId)));
		$res = $qb->executeQuery();
		$json = $res->fetchOne();
		$res->closeCursor();
		$response = is_string($json) ? json_decode($json, true) : null;
		if (!is_array($response)) {
			return null;
		}
		try {
			return isset($response['id']) ? $this->get($family, $uid, (int)$response['id']) : $response;
		} catch (NotFoundException) {
			return $response;
		}
	}

	private function addItem(array $family, string $uid, array $data, ?string $clientId): array {
		if (!$this->families->isShoppingOpen($family) && !$this->families->isParent($family, $uid)) {
			throw new ForbiddenException('Der Einkaufstermin ist vorbei. Jetzt können nur noch Eltern etwas eintragen.');
		}
		if ($clientId !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from('ft_items')
				->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('client_id', $qb->createNamedParameter($clientId)));
			$res = $qb->executeQuery();
			$existing = $res->fetch();
			$res->closeCursor();
			if ($existing) {
				// Wiederholter Request, der vor Version 0.9.0 verarbeitet wurde (ohne ft_requests)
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
		$list = $this->lists->resolve($family, $data['listId'] ?? null, Catalog::classify($name)['category']);

		// Liste ist mit Groceries verknüpft: dorthin schicken statt hier eintragen
		if ($list['groceries'] !== null) {
			$open = $quantity === null ? null : max(0.0, $quantity - ($have ?? 0.0));
			$this->forward($family, $list, [['name' => $name, 'quantity' => $open, 'unit' => $unit, 'note' => $note]], null, null);
			$this->usage->record($family['id'], $name, $quantity, $unit);
			return ['forwarded' => true, 'name' => $name, 'list' => $list];
		}

		// Steht der Artikel schon offen auf der Liste? Dann zusammenführen statt doppelt eintragen
		// (auch über Einheiten hinweg: 500 ml + 1 l = 1,5 l).
		if (($data['merge'] ?? true) !== false) {
			$existing = $this->findOpenByName($family, $name, $list['id']);
			if ($existing !== null && $this->mergeInto($existing, $quantity, $unit, $quantity === null ? null : $have, $note)) {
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
			'list_id' => $this->listParam($qb, $list['id']),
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
		$moveTo = null;
		if (array_key_exists('listId', $data) && $row['status'] !== self::STATUS_SUGGESTED) {
			$moveTo = $this->lists->resolve($family, $data['listId'] ?? self::MAIN_LIST_ID, Catalog::classify((string)$row['name'])['category']);
			if ($moveTo['groceries'] === null) {
				$qb->set('list_id', $this->listParam($qb, $moveTo['id']));
			}
		}
		if (array_key_exists('done', $data) && $row['status'] !== self::STATUS_SUGGESTED) {
			$done = filter_var($data['done'], FILTER_VALIDATE_BOOLEAN);
			$qb->set('status', $qb->createNamedParameter($done ? self::STATUS_DONE : self::STATUS_OPEN));
			$qb->set('done_uid', $qb->createNamedParameter($done ? $uid : null));
			$qb->set('done_at', $qb->createNamedParameter($done ? $this->families->now()->getTimestamp() : null, $done ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL));
		}
		$qb->executeStatement();
		if ($moveTo !== null && $moveTo['groceries'] !== null) {
			// Auf eine Groceries-Liste verschoben: dorthin schicken, hier entfernen
			$this->forwardRows($family, $moveTo, [$this->row($family, $itemId)]);
			return ['id' => $itemId, 'status' => 'forwarded', 'forwarded' => true, 'list' => $moveTo];
		}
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
	public function accept(array $family, string $uid, int $itemId, mixed $haveQuantity = null, mixed $listId = null): array {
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
		$this->usage->record($family['id'], (string)$row['name'], null, $row['unit'] ?: null);
		$list = $this->lists->resolve($family, $listId, Catalog::classify((string)$row['name'])['category']);

		if ($list['groceries'] !== null) {
			$row['have_quantity'] = $have;
			$this->forwardRows($family, $list, [$row]);
			return ['item' => null, 'removed' => false, 'merged' => false, 'forwarded' => true, 'list' => $list];
		}

		// Steht der Artikel schon offen auf der Liste? Dann die Menge dort hineinrechnen.
		$existing = $this->findOpenByName($family, (string)$row['name'], $list['id']);
		if ($existing !== null && $this->mergeInto($existing, $quantity, $row['unit'] ?: null, $have, $row['note'] ?: null)) {
			$this->deleteIds([$itemId]);
			$item = $this->get($family, $uid, (int)$existing['id']);
			$item['merged'] = true;
			return ['item' => $item, 'removed' => false, 'merged' => true];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_items')
			->set('status', $qb->createNamedParameter(self::STATUS_OPEN))
			->set('have_quantity', $qb->createNamedParameter($have))
			->set('list_id', $this->listParam($qb, $list['id']))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		return ['item' => $this->get($family, $uid, $itemId), 'removed' => false, 'merged' => false];
	}

	public function dismiss(array $family, int $itemId): void {
		$row = $this->row($family, $itemId);
		if ($row['status'] !== self::STATUS_SUGGESTED) {
			throw new ValidationException('Das ist kein offener Vorschlag mehr');
		}
		$this->deleteIds([$itemId]);
	}

	/** Alle Vorschläge übernehmen; Doppeltes wird mit offenen Artikeln zusammengeführt */
	public function acceptAll(array $family, string $uid, mixed $listId = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_SUGGESTED)))
			->orderBy('id');
		$res = $qb->executeQuery();
		$ids = array_map('intval', $res->fetchAll(\PDO::FETCH_COLUMN));
		$res->closeCursor();
		foreach ($ids as $id) {
			$this->accept($family, $uid, $id, null, $listId);
		}
		return count($ids);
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

	/**
	 * Zutaten eines festgelegten Rezepts als Vorschläge eintragen.
	 * Mit $isDish ist die eine „Zutat“ das Gericht selbst (freies Gericht ohne Rezept).
	 */
	public function addSuggestions(array $family, string $uid, int $decisionId, array $ingredients, string $source, bool $isDish = false): int {
		$count = 0;
		$now = $this->families->now()->getTimestamp();
		foreach ($ingredients as $line) {
			$p = $isDish
				? ['name' => $this->cleanText($line, 255), 'quantity' => null, 'unit' => null, 'note' => null]
				: IngredientParser::parse((string)$line);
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
				'is_dish' => $qb->createNamedParameter($isDish, IQueryBuilder::PARAM_BOOL),
				'source' => $qb->createNamedParameter(mb_substr($source, 0, 255)),
				'uid' => $qb->createNamedParameter($uid),
				'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
			$count++;
		}
		return $count;
	}

	/**
	 * Einkaufsliste mit dem Wochenplan abgleichen („Einkaufsliste aktualisieren“).
	 *
	 * - Festgelegte Rezept-Gerichte ab heute, deren Zutaten noch nicht übernommen
	 *   wurden, bringen ihre Zutaten als Vorschläge auf die Liste.
	 * - Freie Gerichte ohne Rezept („TK-Pizza“) kommen selbst als Vorschlag auf die
	 *   Liste, damit niemand vergisst, die Zutaten zu ergänzen.
	 * - Vorschläge und offene Artikel von Gerichten, die nicht mehr festgelegt sind,
	 *   verschwinden wieder.
	 * - Selbst eingetragene Artikel (ohne Gericht) und Abgehaktes bleiben immer unberührt.
	 *
	 * @return array{added:int, removed:int, dishes:int}
	 */
	public function sync(array $family, string $uid, ?string $week = null): array {
		$tz = $this->families->timezone($family);
		$today = $this->families->now()->setTimezone($tz)->format('Y-m-d');
		$from = $today;
		$to = null;
		if ($week !== null && $week !== '') {
			try {
				[$y, $w] = WeekHelper::parseWeek($week, $tz, $this->families->now());
			} catch (\InvalidArgumentException $e) {
				throw new ValidationException($e->getMessage());
			}
			$monday = WeekHelper::monday($y, $w, $tz);
			$from = max($today, $monday->format('Y-m-d'));
			$to = $monday->modify('+6 days')->format('Y-m-d');
		}

		$added = 0;
		$dishes = 0;
		foreach ($this->pendingDecisions($family, $from, $to) as $d) {
			$day = WeekHelper::parseDay((string)$d['day'], $tz);
			$source = $d['title'] . ' · ' . self::WEEKDAYS_SHORT[(int)$day->format('N') - 1] . ' ' . $day->format('d.m.');
			if ($d['recipe_id'] === null || $d['recipe_id'] === '') {
				$added += $this->addSuggestions($family, $uid, (int)$d['id'], [(string)$d['title']], $source, true);
				$dishes++;
			} else {
				$recipe = $this->cookbook->recipe($family, (string)$d['recipe_id']);
				if ($recipe !== null && $recipe['ingredients'] !== []) {
					$added += $this->addSuggestions($family, $uid, (int)$d['id'], $recipe['ingredients'], $source);
					$dishes++;
				}
			}
			// Auch ohne lesbares Rezept als erledigt merken, sonst bleibt der Hinweis für immer stehen
			$qb = $this->db->getQueryBuilder();
			$qb->update('ft_decisions')
				->set('synced_at', $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$d['id'], IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}

		$removed = 0;
		$orphans = $this->orphanItems($family);
		if ($orphans !== []) {
			$ids = array_merge(...array_values($orphans));
			foreach (array_chunk($ids, 500) as $chunk) {
				$this->deleteIds($chunk);
			}
			$removed = count($ids);
		}
		// Nach Groceries geschickte Zutaten aufgehobener Gerichte dort wieder entfernen
		foreach ($this->orphanForwards($family) as $f) {
			$removed += $this->groceries->removeDish((string)$f['uid'], (int)$f['groceries_list_id'], (int)$f['decision_id']);
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ft_forwards')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$f['id'], IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
		return ['added' => $added, 'removed' => $removed, 'dishes' => $dishes];
	}

	/**
	 * Ist die Einkaufsliste auf dem Stand des Wochenplans?
	 *
	 * @return array{pending:bool, newDishes:int, removedDishes:int}
	 */
	public function syncStatus(array $family): array {
		$today = $this->families->now()->setTimezone($this->families->timezone($family))->format('Y-m-d');
		$new = count($this->pendingDecisions($family, $today, null));
		$removed = count($this->orphanItems($family)) + count(array_unique(array_column($this->orphanForwards($family), 'decision_id')));
		return ['pending' => $new + $removed > 0, 'newDishes' => $new, 'removedDishes' => $removed];
	}

	/** Festgelegte Gerichte (mit und ohne Rezept), die noch nicht abgeglichen wurden */
	private function pendingDecisions(array $family, string $from, ?string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'day', 'title', 'recipe_id')->from('ft_decisions')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('synced_at'))
			->andWhere($qb->expr()->gte('day', $qb->createNamedParameter($from)))
			->orderBy('day')->addOrderBy('meal')->addOrderBy('id');
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lte('day', $qb->createNamedParameter($to)));
		}
		$res = $qb->executeQuery();
		$rows = $res->fetchAll();
		$res->closeCursor();
		return $rows;
	}

	/**
	 * Nicht abgehakte Artikel aus Gerichten, die nicht mehr festgelegt sind.
	 *
	 * @return array<int, int[]> decision_id => Artikel-IDs
	 */
	private function orphanItems(array $family): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('i.id', 'i.decision_id')->from('ft_items', 'i')
			->leftJoin('i', 'ft_decisions', 'd', $qb->expr()->eq('d.id', 'i.decision_id'))
			->where($qb->expr()->eq('i.family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('i.decision_id'))
			->andWhere($qb->expr()->in('i.status', $qb->createNamedParameter([self::STATUS_SUGGESTED, self::STATUS_OPEN], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->isNull('d.id'));
		$res = $qb->executeQuery();
		$out = [];
		while ($row = $res->fetch()) {
			$out[(int)$row['decision_id']][] = (int)$row['id'];
		}
		$res->closeCursor();
		return $out;
	}

	/** Weitergeleitete Gerichte, die es im Plan nicht mehr gibt */
	private function orphanForwards(array $family): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.*')->from('ft_forwards', 'f')
			->leftJoin('f', 'ft_decisions', 'd', $qb->expr()->eq('d.id', 'f.decision_id'))
			->where($qb->expr()->eq('f.family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('d.id'));
		$res = $qb->executeQuery();
		$rows = $res->fetchAll();
		$res->closeCursor();
		return $rows;
	}

	/**
	 * Artikel in die verknüpfte Groceries-Liste schicken und hier löschen.
	 * Zutaten von Gerichten bekommen das Gericht als Quelle, damit sie beim
	 * Aufheben des Gerichts wieder verschwinden.
	 */
	private function forwardRows(array $family, array $list, array $rows): void {
		$byDecision = [];
		foreach ($rows as $row) {
			$q = $row['quantity'] === null ? null : max(0.0, (float)$row['quantity'] - (float)($row['have_quantity'] ?? 0));
			$byDecision[(int)($row['decision_id'] ?? 0)][] = [
				'item' => ['name' => (string)$row['name'], 'quantity' => $q ?: null, 'unit' => $row['unit'] ?: null, 'note' => $row['note'] ?: null],
				'source' => $row['source'] ?: null,
				'id' => (int)$row['id'],
			];
		}
		foreach ($byDecision as $decisionId => $entries) {
			$this->forward($family, $list, array_column($entries, 'item'), $decisionId ?: null, $entries[0]['source']);
			$this->deleteIds(array_column($entries, 'id'));
		}
	}

	private function forward(array $family, array $list, array $items, ?int $decisionId, ?string $label): void {
		$g = $list['groceries'];
		if ($g['linkedBy'] === null || !$g['available']) {
			throw new ValidationException('Die Liste „' . $list['name'] . '“ ist mit Groceries verknüpft, aber Groceries ist gerade nicht erreichbar');
		}
		$this->groceries->send($g['linkedBy'], $g['listId'], $items, $decisionId === null ? null : GroceriesService::ref($decisionId), $label);
		if ($decisionId !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from('ft_forwards')
				->where($qb->expr()->eq('decision_id', $qb->createNamedParameter($decisionId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('groceries_list_id', $qb->createNamedParameter($g['listId'], IQueryBuilder::PARAM_INT)));
			$res = $qb->executeQuery();
			$has = $res->fetchOne();
			$res->closeCursor();
			if ($has === false) {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('ft_forwards')->values([
					'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
					'decision_id' => $qb->createNamedParameter($decisionId, IQueryBuilder::PARAM_INT),
					'groceries_list_id' => $qb->createNamedParameter($g['listId'], IQueryBuilder::PARAM_INT),
					'uid' => $qb->createNamedParameter($g['linkedBy']),
					'created_at' => $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
				]);
				$qb->executeStatement();
			}
		}
	}

	private function listParam(IQueryBuilder $qb, int $listId): \OCP\DB\QueryBuilder\IParameter {
		return $listId === self::MAIN_LIST_ID
			? $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
			: $qb->createNamedParameter($listId, IQueryBuilder::PARAM_INT);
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

	/** Einheiten, die sich ineinander umrechnen lassen: Einheit => [Basis, Faktor] */
	private const CONVERT = [
		'g' => ['g', 1.0], 'kg' => ['g', 1000.0], 'mg' => ['g', 0.001],
		'ml' => ['ml', 1.0], 'cl' => ['ml', 10.0], 'dl' => ['ml', 100.0], 'l' => ['ml', 1000.0],
		'' => ['stück', 1.0], 'stück' => ['stück', 1.0],
	];

	/**
	 * Zwei Mengen desselben Artikels zusammenrechnen, auch über Einheiten hinweg
	 * (500 ml + 1 l = 1,5 l; 750 g + 500 g = 1,25 kg). Ohne Menge zählt die andere.
	 *
	 * @return ?array{0: ?float, 1: ?string, 2: ?float} Menge, Einheit, schon da – null, wenn die Einheiten nicht passen
	 */
	public static function combine(?float $q1, ?string $u1, ?float $h1, ?float $q2, ?string $u2, ?float $h2): ?array {
		if ($q2 === null) {
			return [$q1, $u1, $h1];
		}
		if ($q1 === null) {
			return [$q2, $u2, $h2];
		}
		$k1 = mb_strtolower(trim((string)$u1));
		$k2 = mb_strtolower(trim((string)$u2));
		if ($k1 === $k2) {
			$have = ($h1 ?? 0.0) + ($h2 ?? 0.0);
			return [$q1 + $q2, $u1, $have > 0 ? $have : null];
		}
		if (!isset(self::CONVERT[$k1], self::CONVERT[$k2]) || self::CONVERT[$k1][0] !== self::CONVERT[$k2][0]) {
			return null;
		}
		[$base, $f1] = self::CONVERT[$k1];
		$f2 = self::CONVERT[$k2][1];
		$total = $q1 * $f1 + $q2 * $f2;
		$have = ($h1 ?? 0.0) * $f1 + ($h2 ?? 0.0) * $f2;
		$div = 1.0;
		$unit = $base === 'stück' ? ($u1 ?: $u2) : $base;
		if ($base === 'g' && $total >= 1000 - 1e-9) {
			[$unit, $div] = ['kg', 1000.0];
		} elseif ($base === 'ml' && $total >= 1000 - 1e-9) {
			[$unit, $div] = ['l', 1000.0];
		}
		return [round($total / $div, 3), $unit, $have > 0 ? round($have / $div, 3) : null];
	}

	/** Neue Menge in einen offenen Artikel hineinrechnen; false, wenn die Einheiten nicht zusammenpassen */
	private function mergeInto(array $row, ?float $quantity, ?string $unit, ?float $have, ?string $note): bool {
		$c = self::combine(
			$row['quantity'] === null ? null : (float)$row['quantity'], $row['unit'] ?: null,
			$row['have_quantity'] === null ? null : (float)$row['have_quantity'],
			$quantity, $unit, $have);
		if ($c === null) {
			return false;
		}
		$notes = array_values(array_unique(array_filter([$row['note'] ?: null, $note])));
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_items')
			->set('quantity', $qb->createNamedParameter($c[0]))
			->set('unit', $qb->createNamedParameter($c[1]))
			->set('have_quantity', $qb->createNamedParameter($c[0] === null ? null : $c[2]))
			->set('note', $qb->createNamedParameter($notes === [] ? null : mb_substr(implode(' · ', $notes), 0, 255)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		return true;
	}

	/**
	 * Doppelte offene Artikel zusammenführen („milch“, „Milch 75 ml“, „Milch 1,5 l“ → ein Eintrag).
	 * Der älteste Artikel bleibt; Artikel mit unvereinbaren Einheiten (z. B. Stück und Liter) bleiben getrennt.
	 *
	 * @return int Anzahl entfernter Doppelungen
	 */
	public function dedupe(array $family): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_OPEN)))
			->orderBy('created_at')->addOrderBy('id');
		$res = $qb->executeQuery();
		$groups = [];
		while ($row = $res->fetch()) {
			$groups[(int)($row['list_id'] ?? 0) . '#' . Catalog::key((string)$row['name'])][] = $row;
		}
		$res->closeCursor();
		$removed = 0;
		foreach ($groups as $rows) {
			if (count($rows) < 2) {
				continue;
			}
			// Der älteste Artikel mit Menge bleibt (sonst der älteste)
			usort($rows, fn ($a, $b) => (($a['quantity'] === null) <=> ($b['quantity'] === null)) ?: ((int)$a['created_at'] <=> (int)$b['created_at']) ?: ((int)$a['id'] <=> (int)$b['id']));
			$target = array_shift($rows);
			foreach ($rows as $other) {
				$ok = $this->mergeInto($target, $other['quantity'] === null ? null : (float)$other['quantity'], $other['unit'] ?: null,
					$other['have_quantity'] === null ? null : (float)$other['have_quantity'], $other['note'] ?: null);
				if (!$ok) {
					continue;
				}
				$this->deleteIds([(int)$other['id']]);
				$target = $this->row($family, (int)$target['id']);
				$removed++;
			}
		}
		return $removed;
	}

	private function findOpenByName(array $family, string $name, int $listId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_items')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(self::STATUS_OPEN)))
			->andWhere($listId === self::MAIN_LIST_ID
				? $qb->expr()->isNull('list_id')
				: $qb->expr()->eq('list_id', $qb->createNamedParameter($listId, IQueryBuilder::PARAM_INT)))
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
			'fromPlan' => $row['decision_id'] !== null,
			// Gericht ohne Rezept als Erinnerung: Zutaten selbst ergänzen
			'isDish' => (bool)($row['is_dish'] ?? false),
			// Liste (0 = Hauptliste); Vorschläge aus dem Plan gehören noch zu keiner
			'listId' => (int)($row['list_id'] ?? 0),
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
