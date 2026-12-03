<?php

declare(strict_types=1);

namespace OCA\Familientisch\Service;

use InvalidArgumentException;
use OCA\Familientisch\Exception\ForbiddenException;
use OCA\Familientisch\Exception\NotFoundException;
use OCA\Familientisch\Exception\ValidationException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Throwable;

/**
 * Wochenplan: Vorschläge, Abstimmung und Festlegung pro Tag und Mahlzeit.
 */
class PlanService {
	private const WEEKDAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
	private const WEEKDAYS_SHORT = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

	public function __construct(
		private IDBConnection $db,
		private FamilyService $families,
		private ShoppingService $shopping,
		private CookbookService $cookbook,
	) {
	}

	public function week(array $family, string $uid, ?string $week): array {
		$tz = $this->families->timezone($family);
		try {
			[$year, $w] = WeekHelper::parseWeek($week, $tz, $this->families->now());
		} catch (InvalidArgumentException $e) {
			throw new ValidationException($e->getMessage());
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
			->andWhere($qb->expr()->lte('day', $qb->createNamedParameter($days[6])));
		$res = $qb->executeQuery();
		$decisions = [];
		while ($row = $res->fetch()) {
			$decisions[$row['day'] . '#' . (int)$row['meal']] = $row;
		}
		$res->closeCursor();

		$today = $this->families->now()->setTimezone($tz)->format('Y-m-d');
		$outDays = [];
		foreach ($days as $i => $day) {
			$meals = [];
			foreach ($family['meals'] as $mi => $mealName) {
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
						'canDelete' => $isParent || ($canEdit && $p['uid'] === $uid),
					];
				}
				// Nach Stimmen sortieren, bei Gleichstand der ältere Vorschlag zuerst
				usort($list, fn ($a, $b) => ($b['votes'] <=> $a['votes']) ?: (($a['createdAt'] <=> $b['createdAt']) ?: $a['id'] <=> $b['id']));
				if ($list !== [] && $list[0]['votes'] > 0) {
					$list[0]['isLeader'] = true;
				}
				$d = $decisions[$day . '#' . $mi] ?? null;
				$meals[] = [
					'index' => $mi,
					'name' => $mealName,
					'decision' => $d === null ? null : $this->serializeDecision($d),
					'proposals' => $list,
				];
			}
			$outDays[] = [
				'date' => $day,
				'weekday' => self::WEEKDAYS[$i],
				'weekdayShort' => self::WEEKDAYS_SHORT[$i],
				'isToday' => $day === $today,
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
			'canDecide' => $isParent,
			'days' => $outDays,
		];
	}

	/** @return array{proposal: array, merged: bool} */
	public function propose(array $family, string $uid, array $data): array {
		$day = (string)($data['date'] ?? $data['day'] ?? '');
		$meal = $this->mealIndex($family, $data['meal'] ?? null);
		$this->families->requireEditableDay($family, $uid, $day);
		$title = trim(preg_replace('/\s+/u', ' ', (string)($data['title'] ?? '')) ?? '');
		$recipeId = isset($data['recipeId']) && $data['recipeId'] !== '' && $data['recipeId'] !== null ? (string)$data['recipeId'] : null;

		if ($recipeId !== null) {
			$recipe = $this->cookbook->recipe($family, $recipeId);
			if ($recipe === null) {
				throw new NotFoundException('Rezept nicht gefunden');
			}
			if ($title === '') {
				$title = $recipe['name'];
			}
		}
		if ($title === '') {
			throw new ValidationException('Bitte ein Gericht eingeben');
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
			$this->addVote((int)$existing['id'], $uid);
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
		// Wer vorschlägt, stimmt automatisch dafür.
		$this->addVote($id, $uid);
		return ['proposal' => $this->proposalSummary($id), 'merged' => false];
	}

	public function deleteProposal(array $family, string $uid, int $proposalId): void {
		$p = $this->proposal($family, $proposalId);
		if (!$this->families->isParent($family, $uid)) {
			if ($p['uid'] !== $uid) {
				throw new ForbiddenException('Nur eigene Vorschläge können gelöscht werden');
			}
			$this->families->requireEditableDay($family, $uid, $p['day']);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_votes')->where($qb->expr()->eq('proposal_id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_proposals')->where($qb->expr()->eq('id', $qb->createNamedParameter($proposalId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function vote(array $family, string $uid, int $proposalId): array {
		$p = $this->proposal($family, $proposalId);
		$this->families->requireEditableDay($family, $uid, $p['day']);
		$this->addVote($proposalId, $uid);
		return $this->proposalSummary($proposalId);
	}

	public function unvote(array $family, string $uid, int $proposalId): array {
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
	 * Bei einem Rezept landen die Zutaten als Vorschlag auf der Einkaufsliste.
	 */
	public function decide(array $family, string $uid, array $data): array {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException('Nur Eltern können festlegen, was es gibt');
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
			throw new ValidationException($e->getMessage());
		}
		if ($meal >= count($family['meals'])) {
			throw new ValidationException('Diese Mahlzeit gibt es nicht');
		}

		$recipe = null;
		if ($recipeId !== null) {
			$recipe = $this->cookbook->recipe($family, $recipeId);
			if ($recipe === null && $proposalId === null) {
				throw new NotFoundException('Rezept nicht gefunden');
			}
			if ($title === '' && $recipe !== null) {
				$title = $recipe['name'];
			}
		}
		if ($title === '') {
			throw new ValidationException('Bitte ein Gericht eingeben');
		}

		$this->db->beginTransaction();
		try {
			$this->deleteDecision($family, $day, $meal);
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ft_decisions')->values([
				'family_id' => $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT),
				'day' => $qb->createNamedParameter($day),
				'meal' => $qb->createNamedParameter($meal, IQueryBuilder::PARAM_INT),
				'proposal_id' => $qb->createNamedParameter($proposalId, $proposalId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'title' => $qb->createNamedParameter(mb_substr($title, 0, 255)),
				'recipe_id' => $qb->createNamedParameter($recipeId),
				'uid' => $qb->createNamedParameter($uid),
				'created_at' => $qb->createNamedParameter($this->families->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
			$decisionId = $qb->getLastInsertId();

			$added = 0;
			if ($recipe !== null && $recipe['ingredients'] !== []) {
				$d = WeekHelper::parseDay($day, $this->families->timezone($family));
				$source = $title . ' · ' . self::WEEKDAYS_SHORT[(int)$d->format('N') - 1] . ' ' . $d->format('d.m.');
				$added = $this->shopping->addSuggestions($family, $uid, $decisionId, $recipe['ingredients'], $source);
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		$row = $this->decisionRow($family, $day, $meal);
		return ['decision' => $this->serializeDecision($row), 'suggestionsAdded' => $added];
	}

	/** Festlegung aufheben; noch nicht bestätigte Zutaten verschwinden wieder */
	public function undecide(array $family, string $uid, string $day, int $meal): void {
		if (!$this->families->isParent($family, $uid)) {
			throw new ForbiddenException('Nur Eltern können eine Festlegung aufheben');
		}
		if ($this->decisionRow($family, $day, $meal) === null) {
			throw new NotFoundException('Für diese Mahlzeit ist nichts festgelegt');
		}
		$this->deleteDecision($family, $day, $meal);
	}

	private function deleteDecision(array $family, string $day, int $meal): void {
		$row = $this->decisionRow($family, $day, $meal);
		if ($row === null) {
			return;
		}
		$this->shopping->removeSuggestions((int)$row['id']);
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_decisions')->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	private function decisionRow(array $family, string $day, int $meal): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_decisions')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->andWhere($qb->expr()->eq('meal', $qb->createNamedParameter($meal, IQueryBuilder::PARAM_INT)));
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
			throw new NotFoundException('Vorschlag nicht gefunden');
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
			throw new ValidationException('Bitte eine Mahlzeit angeben');
		}
		$i = (int)$meal;
		if ($i < 0 || $i >= count($family['meals'])) {
			throw new ValidationException('Diese Mahlzeit gibt es nicht');
		}
		return $i;
	}
}
