<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use InvalidArgumentException;
use OCA\Familytable\Exception\ForbiddenException;
use OCA\Familytable\Exception\NotFoundException;
use OCA\Familytable\Exception\ValidationException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use Throwable;

/**
 * Wochenplan: Vorschläge, Abstimmung und Festlegung pro Tag und Mahlzeit.
 */
class PlanService {
	private const WEEKDAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
	private const WEEKDAYS_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
	/** Höchstens so viele Gerichte pro Mahlzeit */
	private const MAX_DISHES = 8;

	public function __construct(
		private IDBConnection $db,
		private FamilyService $families,
		private ShoppingService $shopping,
		private CookbookService $cookbook,
		private IL10N $l,
	) {
	}

	public function week(array $family, string $uid, ?string $week): array {
		$tz = $this->families->timezone($family);
		try {
			[$year, $w] = WeekHelper::parseWeek($week, $tz, $this->families->now());
		} catch (InvalidArgumentException $e) {
			throw new ValidationException($this->l->t($e->getMessage()));
		}
		$monday = WeekHelper::monday($year, $w, $tz);
		$days = [];
		for ($i = 0; $i < 7; $i++) {
			$days[] = $monday->modify('+' . $i . ' days')->format('Y-m-d');
		}
		$isParent = $this->families->isParent($family, $uid);
		$deadline = $this->families->voteDeadline($family, $year, $w);
		$votingOpen = $this->families->now() < $deadline;
		$canEdit = $isParent || $votingOpen;

		// Vorschläge und Stimmen der Woche laden
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_proposals')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('day', $qb->createNamedParameter($days[0])))
			->andWhere($qb->expr()->lte('day', $qb->createNamedParameter($days[6])))
			->orderBy('created_at')->addOrderBy('id');
		$res = $qb->executeQuery();
		$proposals = [];
		while ($row = $res->fetch()) {
			$proposals[(int)$row['id']] = $row;
		}
		$res->closeCursor();

		$votes = [];
		foreach (array_chunk(array_keys($proposals), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('proposal_id', 'uid')->from('ft_votes')
				->where($qb->expr()->in('proposal_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('created_at')->addOrderBy('id');
			$res = $qb->executeQuery();
			while ($row = $res->fetch()) {
				$votes[(int)$row['proposal_id']][] = (string)$row['uid'];
			}
			$res->closeCursor();
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_decisions')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('day', $qb->createNamedParameter($days[0])))
			->andWhere($qb->expr()->lte('day', $qb->createNamedParameter($days[6])))
			->orderBy('created_at')->addOrderBy('id');
		$res = $qb->executeQuery();
		// Pro Mahlzeit können mehrere Gerichte festgelegt sein (Klöße + Rotkraut)
		$decisions = [];
		while ($row = $res->fetch()) {
			$decisions[$row['day'] . '#' . (int)$row['meal']][] = $row;
		}
		$res->closeCursor();

		$today = $this->families->now()->setTimezone($tz)->format('Y-m-d');
		// Zählt nur Mahlzeiten ab heute; Vergangenes muss niemand mehr festlegen
		$stats = ['slots' => 0, 'decided' => 0, 'undecidedWithLeader' => 0];
		$outDays = [];
		foreach ($days as $i => $day) {
			$meals = [];
			foreach ($family['meals'] as $mi => $mealName) {
				$slotDecisions = $decisions[$day . '#' . $mi] ?? [];
				$decidedProposals = array_map(fn ($d) => $d['proposal_id'] === null ? null : (int)$d['proposal_id'], $slotDecisions);
				$list = [];
				foreach ($proposals as $id => $p) {
					if ($p['day'] !== $day || (int)$p['meal'] !== $mi) {
						continue;
					}
					$voters = $votes[$id] ?? [];
					$list[] = [
						'id' => $id,
						'title' => (string)$p['title'],
						'recipeId' => $p['recipe_id'] ?: null,
						'recipeUrl' => $p['recipe_id'] ? $this->cookbook->recipeUrl((string)$p['recipe_id']) : null,
						'createdBy' => (string)$p['uid'],
						'createdByDisplayName' => $this->families->displayName((string)$p['uid']),
						'createdAt' => (int)$p['created_at'],
						'votes' => count($voters),
						'voters' => array_map(fn ($v) => ['uid' => $v, 'displayName' => $this->families->displayName($v)], $voters),
						'myVote' => in_array($uid, $voters, true),
						'isLeader' => false,
						'isDecided' => in_array($id, $decidedProposals, true),
						'canDelete' => $isParent || ($p['uid'] === $uid && $day >= $today),
					];
				}
				// Nach Stimmen sortieren, bei Gleichstand der ältere Vorschlag zuerst
				usort($list, fn ($a, $b) => ($b['votes'] <=> $a['votes']) ?: (($a['createdAt'] <=> $b['createdAt']) ?: $a['id'] <=> $b['id']));
				if ($list !== [] && $list[0]['votes'] > 0) {
					$list[0]['isLeader'] = true;
				}
				if ($day >= $today) {
					$stats['slots']++;
					if ($slotDecisions !== []) {
						$stats['decided']++;
					} elseif ($list !== [] && $list[0]['isLeader']) {
						$stats['undecidedWithLeader']++;
					}
				}
				$meals[] = [
					'index' => $mi,
					'name' => $mealName,
					// decision: das erste Gericht (wie bis 0.7), decisions: alle Gerichte der Mahlzeit
					'decision' => $slotDecisions === [] ? null : $this->serializeDecision($slotDecisions[0]),
					'decisions' => array_map(fn ($d) => $this->serializeDecision($d), $slotDecisions),
					'proposals' => $list,
				];
			}
			$outDays[] = [
				'date' => $day,
				'weekday' => self::WEEKDAYS[$i],
				'weekdayShort' => self::WEEKDAYS_SHORT[$i],
				'isToday' => $day === $today,
				'isWeekend' => $i >= 5,
				'canPropose' => $isParent || $day >= $today,
				'meals' => $meals,
			];
		}

		[$py, $pw] = WeekHelper::shift($year, $w, -1, $tz);
		[$ny, $nw] = WeekHelper::shift($year, $w, 1, $tz);
		[$ty, $tw] = WeekHelper::parseWeek(null, $tz, $this->families->now());
		return [
			'week' => WeekHelper::format($year, $w),
			'year' => $year,
			'weekNumber' => $w,
			'start' => $days[0],
			'end' => $days[6],
			'previousWeek' => WeekHelper::format($py, $pw),
			'nextWeek' => WeekHelper::format($ny, $nw),
			'currentWeek' => WeekHelper::format($ty, $tw),
			'voteDeadline' => $this->families->iso($deadline, $family),
			'votingOpen' => $votingOpen,
			'canEdit' => $canEdit,
			'canPropose' => $isParent || $days[6] >= $today,
			'canDecide' => $isParent,
			'phase' => $this->phase($days[6] < $today, $votingOpen, $stats),
			'stats' => $stats,
			'shoppingSync' => $this->shopping->syncStatus($family),
			'days' => $outDays,
		];
	}

	/**
	 * Wo steht die Woche?
	 * voting: Stichtag noch nicht erreicht, alle schlagen vor und stimmen ab.
	 * deciding: Abstimmung vorbei, es gibt Spitzenreiter, die noch nicht festgelegt sind
	 *           (oder es ist noch gar nichts festgelegt).
	 * shopping: alles mit Stimmen ist festgelegt, jetzt die Einkaufsliste abgleichen.
	 * past: Woche ist vorbei.
	 */
	private function phase(bool $past, bool $votingOpen, array $stats): string {
		if ($past) {
			return 'past';
		}
		if ($votingOpen) {
			return 'voting';
		}
		if ($stats['undecidedWithLeader'] > 0 || ($stats['decided'] === 0 && $stats['slots'] > 0)) {
			return 'deciding';
		}
		return 'shopping';
	}

	/**
	 * Spitzenreiter übernehmen (nur Eltern): Jede noch offene Mahlzeit ab heute,
	 * für die es einen Vorschlag mit den meisten Stimmen gibt, wird damit festgelegt.
	 * Bereits Festgelegtes bleibt, wie es ist.
	 */
	public function decideLeaders(array $family, string $uid, ?string $week): array {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException($this->l->t('Nur Eltern können festlegen, was es gibt'));
		}
		$plan = $this->week($family, $uid, $week);
		$today = $this->families->now()->setTimezone($this->families->timezone($family))->format('Y-m-d');
		$decided = [];
		foreach ($plan['days'] as $day) {
			if ($day['date'] < $today) {
				continue;
			}
			foreach ($day['meals'] as $meal) {
				if ($meal['decision'] !== null || $meal['proposals'] === [] || !$meal['proposals'][0]['isLeader']) {
					continue;
				}
				$decided[] = $this->decide($family, $uid, ['proposalId' => $meal['proposals'][0]['id']])['decision'];
			}
		}
		return ['decided' => count($decided), 'decisions' => $decided];
	}

	/** @return array{proposal: array, merged: bool} */
	public function propose(array $family, string $uid, array $data): array {
		$day = (string)($data['date'] ?? $data['day'] ?? '');
		$meal = $this->mealIndex($family, $data['meal'] ?? null);
		$this->families->requireProposableDay($family, $uid, $day);
		// Nach dem Stichtag dürfen Kinder noch vorschlagen, aber nicht mehr abstimmen.
		$mayVote = $this->families->canVoteDay($family, $uid, $day);
		$title = trim(preg_replace('/\s+/u', ' ', (string)($data['title'] ?? '')) ?? '');
		$recipeId = isset($data['recipeId']) && $data['recipeId'] !== '' && $data['recipeId'] !== null ? (string)$data['recipeId'] : null;

		if ($recipeId !== null) {
			$recipe = $this->cookbook->recipe($family, $recipeId);
			if ($recipe === null) {
				throw new NotFoundException($this->l->t('Rezept nicht gefunden'));
			}
			if ($title === '') {
				$title = $recipe['name'];
			}
		}
		if ($title === '') {
			throw new ValidationException($this->l->t('Bitte ein Gericht eingeben'));
		}
		$title = mb_substr($title, 0, 255);

		// Gibt es das Gericht schon? Dann zählt es als Stimme.
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_proposals')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->andWhere($qb->expr()->eq('meal', $qb->createNamedParameter($meal, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$existing = null;
		while ($row = $res->fetch()) {
			$sameRecipe = $recipeId !== null && $row['recipe_id'] === $recipeId;
			$sameTitle = mb_strtolower(trim((string)$row['title'])) === mb_strtolower($title);
			if ($sameRecipe || $sameTitle) {
				$existing = $row;
				break;
			}
		}
		$res->closeCursor();

		if ($existing !== null) {
			if ($mayVote) {
				$this->addVote((int)$existing['id'], $uid);
			}
			return ['proposal' => $this->proposalSummary((int)$existing['id']), 'merged' => true];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->insert('ft_proposals')->values([
			'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
			'day' => $qb->createNamedParameter($day),
			'meal' => $qb->createNamedParameter($meal, IQueryBuilder::PARAM_INT),
			'title' => $qb->createNamedParameter($title),
			'recipe_id' => $qb->createNamedParameter($recipeId),
			'uid' => $qb->createNamedParameter($uid),
			'created_at' => $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
		$id = $qb->getLastInsertId();
		// Wer vorschlägt, stimmt automatisch dafür (solange abstimmen erlaubt ist).
		if ($mayVote) {
			$this->addVote($id, $uid);
		}
		return ['proposal' => $this->proposalSummary($id), 'merged' => false];
	}

	public function deleteProposal(array $family, string $uid, int $proposalId): void {
		$p = $this->proposal($family, $proposalId);
		if (!$this->families->isParent($family, $uid)) {
			if ($p['uid'] !== $uid) {
				throw new ForbiddenException($this->l->t('Nur eigene Vorschläge können gelöscht werden'));
			}
			$this->families->requireProposableDay($family, $uid, $p['day']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_votes')->where($qb->expr()->eq('proposal_id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_proposals')->where($qb->expr()->eq('id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Abstimmen. Eltern dürfen mit $forUid im Namen eines Mitglieds abstimmen
	 * (z. B. Anzeigemodus am Familien-iPad); es gelten dann dessen Regeln (Stichtag).
	 */
	public function vote(array $family, string $uid, int $proposalId, ?string $forUid = null): array {
		$uid = $this->voter($family, $uid, $forUid);
		$p = $this->proposal($family, $proposalId);
		$this->families->requireEditableDay($family, $uid, $p['day']);
		$this->addVote($proposalId, $uid);
		return $this->proposalSummary($proposalId);
	}

	private function voter(array $family, string $uid, ?string $forUid): string {
		if ($forUid === null || $forUid === '' || $forUid === $uid) {
			return $uid;
		}
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException($this->l->t('Nur Eltern können für andere abstimmen'));
		}
		if (!$this->families->isMember($family, $forUid)) {
			throw new NotFoundException($this->l->t('Diese Person gehört nicht zur Familie'));
		}
		return $forUid;
	}

	public function unvote(array $family, string $uid, int $proposalId, ?string $forUid = null): array {
		$uid = $this->voter($family, $uid, $forUid);
		$p = $this->proposal($family, $proposalId);
		$this->families->requireEditableDay($family, $uid, $p['day']);
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_votes')
			->where($qb->expr()->eq('proposal_id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
		return $this->proposalSummary($proposalId);
	}

	/**
	 * Mahlzeit festlegen (nur Eltern): entweder einen Vorschlag (proposalId)
	 * oder direkt ein Gericht (title und/oder recipeId).
	 * Ohne add ersetzt das Gericht alles, was für die Mahlzeit festgelegt war;
	 * mit add: true kommt es dazu (z. B. Rotkraut zu den Klößen, Beilage für die Kinder).
	 * Die Einkaufsliste ändert sich erst mit „Einkaufsliste aktualisieren“.
	 */
	public function decide(array $family, string $uid, array $data): array {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException($this->l->t('Nur Eltern können festlegen, was es gibt'));
		}
		$proposalId = isset($data['proposalId']) && $data['proposalId'] !== null && $data['proposalId'] !== '' ? (int)$data['proposalId'] : null;
		if ($proposalId !== null) {
			$p = $this->proposal($family, $proposalId);
			$day = $p['day'];
			$meal = (int)$p['meal'];
			$title = (string)$p['title'];
			$recipeId = $p['recipe_id'] ?: null;
		} else {
			$day = (string)($data['date'] ?? $data['day'] ?? '');
			$meal = $this->mealIndex($family, $data['meal'] ?? null);
			$title = trim((string)($data['title'] ?? ''));
			$recipeId = isset($data['recipeId']) && $data['recipeId'] !== '' && $data['recipeId'] !== null ? (string)$data['recipeId'] : null;
		}
		try {
			WeekHelper::parseDay($day, $this->families->timezone($family));
		} catch (InvalidArgumentException $e) {
			throw new ValidationException($this->l->t($e->getMessage()));
		}
		if ($meal >= count($family['meals'])) {
			throw new ValidationException($this->l->t('Diese Mahlzeit gibt es nicht'));
		}

		$recipe = null;
		if ($recipeId !== null) {
			$recipe = $this->cookbook->recipe($family, $recipeId);
			if ($recipe === null && $proposalId === null) {
				throw new NotFoundException($this->l->t('Rezept nicht gefunden'));
			}
			if ($title === '' && $recipe !== null) {
				$title = $recipe['name'];
			}
		}
		if ($title === '') {
			throw new ValidationException($this->l->t('Bitte ein Gericht eingeben'));
		}

		$add = filter_var($data['add'] ?? false, FILTER_VALIDATE_BOOLEAN);
		$title = mb_substr($title, 0, 255);
		$current = $this->decisionRows($family, $day, $meal);
		$same = fn (array $row) => ($proposalId !== null && $row['proposal_id'] !== null && (int)$row['proposal_id'] === $proposalId)
			|| ((string)$row['title'] === $title && ($row['recipe_id'] ?: null) === $recipeId);
		// Gleiches Gericht nochmal festgelegt: nichts ändern (Einkaufsliste bleibt abgeglichen)
		foreach ($current as $row) {
			if ($same($row) && ($add || count($current) === 1)) {
				return ['decision' => $this->serializeDecision($row), 'suggestionsAdded' => 0];
			}
		}
		if ($add && count($current) >= self::MAX_DISHES) {
			throw new ValidationException($this->l->t('Mehr als %s Gerichte pro Mahlzeit gehen nicht', [self::MAX_DISHES]));
		}

		$this->db->beginTransaction();
		try {
			if (!$add) {
				$this->deleteDecisions($family, $day, $meal);
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ft_decisions')->values([
				'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
				'day' => $qb->createNamedParameter($day),
				'meal' => $qb->createNamedParameter($meal, IQueryBuilder::PARAM_INT),
				'proposal_id' => $qb->createNamedParameter($proposalId, $proposalId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'title' => $qb->createNamedParameter($title),
				'recipe_id' => $qb->createNamedParameter($recipeId),
				'uid' => $qb->createNamedParameter($uid),
				'created_at' => $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
			$id = $qb->getLastInsertId();
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		$row = $this->decisionById($family, $id);
		// Zutaten kommen erst mit „Einkaufsliste aktualisieren“ (ShoppingService::sync) auf die Liste
		return ['decision' => $this->serializeDecision($row), 'suggestionsAdded' => 0];
	}

	/**
	 * Alles für eine Mahlzeit Festgelegte aufheben; die Zutaten verschwinden beim
	 * nächsten Abgleich der Einkaufsliste.
	 */
	public function undecide(array $family, string $uid, string $day, int $meal): void {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException($this->l->t('Nur Eltern können eine Festlegung aufheben'));
		}
		if ($this->decisionRows($family, $day, $meal) === []) {
			throw new NotFoundException($this->l->t('Für diese Mahlzeit ist nichts festgelegt'));
		}
		$this->deleteDecisions($family, $day, $meal);
	}

	/** Ein einzelnes Gericht aus einer Mahlzeit nehmen (z. B. nur das Rotkraut) */
	public function undecideOne(array $family, string $uid, int $decisionId): void {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException($this->l->t('Nur Eltern können eine Festlegung aufheben'));
		}
		if ($this->decisionById($family, $decisionId) === null) {
			throw new NotFoundException($this->l->t('Dieses Gericht ist nicht festgelegt'));
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_decisions')->where($qb->expr()->eq('id', $qb->createNamedParameter($decisionId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	private function deleteDecisions(array $family, string $day, int $meal): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_decisions')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->andWhere($qb->expr()->eq('meal', $qb->createNamedParameter($meal, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** @return list<array> */
	private function decisionRows(array $family, string $day, int $meal): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_decisions')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->andWhere($qb->expr()->eq('meal', $qb->createNamedParameter($meal, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at')->addOrderBy('id');
		$res = $qb->executeQuery();
		$rows = $res->fetchAll();
		$res->closeCursor();
		return $rows;
	}

	private function decisionById(array $family, int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_decisions')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return $row ?: null;
	}

	private function serializeDecision(array $d): array {
		return [
			'id' => (int)$d['id'],
			'date' => (string)$d['day'],
			'meal' => (int)$d['meal'],
			'title' => (string)$d['title'],
			'recipeId' => $d['recipe_id'] ?: null,
			'recipeUrl' => $d['recipe_id'] ? $this->cookbook->recipeUrl((string)$d['recipe_id']) : null,
			'proposalId' => $d['proposal_id'] === null ? null : (int)$d['proposal_id'],
			'decidedBy' => (string)$d['uid'],
			'decidedByDisplayName' => $this->families->displayName((string)$d['uid']),
			'decidedAt' => (int)$d['created_at'],
			// Nur bei Rezepten: Sind die Zutaten schon auf die Einkaufsliste übernommen?
			'onShoppingList' => $d['recipe_id'] ? ($d['synced_at'] ?? null) !== null : null,
			// Für alle Gerichte: schon mit der Einkaufsliste abgeglichen? (freie Gerichte als Erinnerung)
			'shoppingSynced' => ($d['synced_at'] ?? null) !== null,
		];
	}

	private function proposal(array $family, int $proposalId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_proposals')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		if (!$row) {
			throw new NotFoundException($this->l->t('Vorschlag nicht gefunden'));
		}
		return $row;
	}

	private function proposalSummary(int $proposalId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.*')->selectAlias($qb->func()->count('v.id'), 'votes')
			->from('ft_proposals', 'p')
			->leftJoin('p', 'ft_votes', 'v', $qb->expr()->eq('v.proposal_id', 'p.id'))
			->where($qb->expr()->eq('p.id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)))
			->groupBy('p.id', 'p.family_id', 'p.day', 'p.meal', 'p.title', 'p.recipe_id', 'p.uid', 'p.created_at');
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return [
			'id' => (int)$row['id'],
			'date' => (string)$row['day'],
			'meal' => (int)$row['meal'],
			'title' => (string)$row['title'],
			'recipeId' => $row['recipe_id'] ?: null,
			'votes' => (int)$row['votes'],
		];
	}

	private function addVote(int $proposalId, string $uid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ft_votes')
			->where($qb->expr()->eq('proposal_id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
		$res = $qb->executeQuery();
		$has = $res->fetch();
		$res->closeCursor();
		if ($has) {
			return;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ft_votes')->values([
				'proposal_id' => $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT),
				'uid' => $qb->createNamedParameter($uid),
				'created_at' => $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
		} catch (DbException $e) {
			// Doppelklick: gleichzeitige Stimme ist schon gespeichert
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}

	private function mealIndex(array $family, mixed $meal): int {
		if ($meal === null || $meal === '' || !is_numeric($meal)) {
			throw new ValidationException($this->l->t('Bitte eine Mahlzeit angeben'));
		}
		$i = (int)$meal;
		if ($i < 0 || $i >= count($family['meals'])) {
			throw new ValidationException($this->l->t('Diese Mahlzeit gibt es nicht'));
		}
		return $i;
	}
}
