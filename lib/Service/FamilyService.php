<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Familytable\Exception\ConflictException;
use OCA\Familytable\Exception\ForbiddenException;
use OCA\Familytable\Exception\NotFoundException;
use OCA\Familytable\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Throwable;

/**
 * Familien, Rechte, Stichtage und Zeitzone.
 * Eine Familie ist eine Nextcloud-Gruppe; Mitglied ist, wer in der Gruppe ist.
 */
class FamilyService {
	public const DEFAULT_MEALS = ['Mittagessen', 'Abendessen'];
	public const MAX_MEALS = 6;

	public function __construct(
		private IDBConnection $db,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private IConfig $config,
		private ITimeFactory $time,
	) {
	}

	public function now(): DateTimeImmutable {
		return $this->time->now();
	}

	/** Familien, in deren Gruppe die Person ist */
	public function listForUser(string $uid): array {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return [];
		}
		$gids = $this->groupManager->getUserGroupIds($user);
		if ($gids === []) {
			return [];
		}
		$result = [];
		foreach (array_chunk($gids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ft_families')
				->where($qb->expr()->in('group_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
				->orderBy('name')->addOrderBy('id');
			$res = $qb->executeQuery();
			while ($row = $res->fetch()) {
				$result[] = $this->hydrate($row);
			}
			$res->closeCursor();
		}
		usort($result, fn ($a, $b) => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);
		return $result;
	}

	/** Gruppen der Person, aus denen noch keine Familie angelegt wurde */
	public function availableGroups(string $uid): array {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return [];
		}
		$used = array_map(fn ($f) => $f['groupId'], $this->listForUser($uid));
		$out = [];
		foreach ($this->groupManager->getUserGroups($user) as $group) {
			if ($group->getGID() === 'admin' || in_array($group->getGID(), $used, true)) {
				continue;
			}
			$out[] = ['id' => $group->getGID(), 'displayName' => $group->getDisplayName(), 'memberCount' => $group->count()];
		}
		usort($out, fn ($a, $b) => strcasecmp($a['displayName'], $b['displayName']));
		return $out;
	}

	public function find(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_families')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return $row ? $this->hydrate($row) : null;
	}

	/** Familie laden und prüfen, ob die Person dazugehört (sonst 404, um nichts zu verraten) */
	public function requireMember(int $familyId, string $uid): array {
		$family = $this->find($familyId);
		if ($family === null || !$this->isMember($family, $uid)) {
			throw new NotFoundException('Familie nicht gefunden');
		}
		return $family;
	}

	public function requireParent(int $familyId, string $uid): array {
		$family = $this->requireMember($familyId, $uid);
		if (!$this->isParent($family, $uid)) {
			throw new ForbiddenException('Nur Eltern dürfen das ändern');
		}
		return $family;
	}

	public function isMember(array $family, string $uid): bool {
		return $this->groupManager->isInGroup($uid, $family['groupId']);
	}

	public function isParent(array $family, string $uid): bool {
		return $uid === $family['ownerUid'] || in_array($uid, $family['parents'], true);
	}

	public function create(string $uid, string $groupId, ?string $name): array {
		$group = $this->groupManager->get($groupId);
		if ($group === null || !$this->groupManager->isInGroup($uid, $groupId)) {
			throw new NotFoundException('Gruppe nicht gefunden');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ft_families')->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)));
		$res = $qb->executeQuery();
		$exists = $res->fetch();
		$res->closeCursor();
		if ($exists) {
			throw new ConflictException('Für diese Gruppe gibt es schon eine Familie');
		}
		$name = trim((string)$name) !== '' ? $this->cleanName($name) : $group->getDisplayName();

		$qb = $this->db->getQueryBuilder();
		$qb->insert('ft_families')->values([
			'group_id' => $qb->createNamedParameter($groupId),
			'name' => $qb->createNamedParameter(mb_substr($name, 0, 128)),
			'owner_uid' => $qb->createNamedParameter($uid),
			'parents' => $qb->createNamedParameter(json_encode([$uid])),
			'meals' => $qb->createNamedParameter(json_encode(self::DEFAULT_MEALS)),
			'vote_weekday' => $qb->createNamedParameter(5, IQueryBuilder::PARAM_INT),
			'vote_time' => $qb->createNamedParameter('18:00'),
			'timezone' => $qb->createNamedParameter($this->userTimezone($uid)),
			'cookbook_uid' => $qb->createNamedParameter($uid),
			'created_at' => $qb->createNamedParameter($this->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
		]);
		$qb->executeStatement();
		return $this->find($qb->getLastInsertId());
	}

	public function update(int $familyId, string $uid, array $data): array {
		$family = $this->requireParent($familyId, $uid);
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_families')->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
		$changed = false;

		if (array_key_exists('name', $data)) {
			$qb->set('name', $qb->createNamedParameter($this->cleanName((string)$data['name'])));
			$changed = true;
		}
		if (array_key_exists('meals', $data)) {
			$qb->set('meals', $qb->createNamedParameter(json_encode($this->cleanMeals($data['meals']))));
			$changed = true;
		}
		if (array_key_exists('voteWeekday', $data)) {
			$d = (int)$data['voteWeekday'];
			if ($d < 1 || $d > 7) {
				throw new ValidationException('Wochentag muss zwischen 1 (Montag) und 7 (Sonntag) liegen');
			}
			$qb->set('vote_weekday', $qb->createNamedParameter($d, IQueryBuilder::PARAM_INT));
			$changed = true;
		}
		if (array_key_exists('voteTime', $data)) {
			try {
				[$h, $m] = WeekHelper::parseTime((string)$data['voteTime']);
			} catch (\InvalidArgumentException $e) {
				throw new ValidationException($e->getMessage());
			}
			$qb->set('vote_time', $qb->createNamedParameter(sprintf('%02d:%02d', $h, $m)));
			$changed = true;
		}
		if (array_key_exists('shoppingWeekday', $data)) {
			$d = $data['shoppingWeekday'];
			if ($d === null || $d === '') {
				$qb->set('shopping_weekday', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
			} else {
				$d = (int)$d;
				if ($d < 1 || $d > 7) {
					throw new ValidationException('Einkaufstag muss zwischen 1 (Montag) und 7 (Sonntag) liegen');
				}
				$qb->set('shopping_weekday', $qb->createNamedParameter($d, IQueryBuilder::PARAM_INT));
			}
			$changed = true;
		}
		if (array_key_exists('shoppingTime', $data)) {
			$t = $data['shoppingTime'];
			if ($t === null || $t === '') {
				$qb->set('shopping_time', $qb->createNamedParameter(null));
			} else {
				try {
					[$h, $m] = WeekHelper::parseTime((string)$t);
				} catch (\InvalidArgumentException $e) {
					throw new ValidationException($e->getMessage());
				}
				$qb->set('shopping_time', $qb->createNamedParameter(sprintf('%02d:%02d', $h, $m)));
			}
			$changed = true;
		}
		if (array_key_exists('timezone', $data)) {
			$tz = (string)$data['timezone'];
			if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) {
				throw new ValidationException('Unbekannte Zeitzone');
			}
			$qb->set('timezone', $qb->createNamedParameter($tz));
			$changed = true;
		}
		if ($changed) {
			$qb->executeStatement();
		}
		return $this->find($family['id']);
	}

	/** Eltern festlegen. Wer die Familie angelegt hat, bleibt immer Elternteil. */
	public function setParents(int $familyId, string $uid, array $uids): array {
		$family = $this->requireParent($familyId, $uid);
		$clean = [$family['ownerUid']];
		foreach ($uids as $u) {
			$u = (string)$u;
			if (!$this->isMember($family, $u)) {
				throw new ValidationException('„' . $u . '“ gehört nicht zur Familie');
			}
			$clean[] = $u;
		}
		$clean = array_values(array_unique($clean));
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_families')
			->set('parents', $qb->createNamedParameter(json_encode($clean)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
		return $this->find($familyId);
	}

	public function setCookbook(int $familyId, ?string $cookbookUid, ?string $folder): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_families')
			->set('cookbook_uid', $qb->createNamedParameter($cookbookUid))
			->set('cookbook_folder', $qb->createNamedParameter($folder))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function setShoppingDeadline(int $familyId, ?int $timestamp): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_families')
			->set('shopping_deadline', $qb->createNamedParameter($timestamp, $timestamp === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Familie mit allen Daten löschen (nur wer sie angelegt hat) */
	public function delete(int $familyId, string $uid): void {
		$family = $this->requireMember($familyId, $uid);
		if ($family['ownerUid'] !== $uid) {
			throw new ForbiddenException('Nur wer die Familie angelegt hat, kann sie löschen');
		}
		$this->db->beginTransaction();
		try {
			$sub = $this->db->getQueryBuilder();
			$sub->select('id')->from('ft_proposals')->where($sub->expr()->eq('family_id', $sub->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
			$res = $sub->executeQuery();
			$ids = [];
			while ($row = $res->fetch()) {
				$ids[] = (int)$row['id'];
			}
			$res->closeCursor();
			foreach (array_chunk($ids, 500) as $chunk) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('ft_votes')->where($qb->expr()->in('proposal_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
				$qb->executeStatement();
			}
			foreach (['ft_proposals', 'ft_decisions', 'ft_items'] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
				$qb->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ft_families')->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function members(array $family): array {
		$group = $this->groupManager->get($family['groupId']);
		if ($group === null) {
			return [];
		}
		$out = [];
		foreach ($group->getUsers() as $user) {
			$out[] = [
				'uid' => $user->getUID(),
				'displayName' => $user->getDisplayName(),
				'isParent' => $this->isParent($family, $user->getUID()),
				'isOwner' => $user->getUID() === $family['ownerUid'],
			];
		}
		usort($out, fn ($a, $b) => ($b['isParent'] <=> $a['isParent']) ?: strcasecmp($a['displayName'], $b['displayName']));
		return $out;
	}

	public function displayName(string $uid): string {
		return $this->userManager->getDisplayName($uid) ?? $uid;
	}

	public function timezone(array $family): DateTimeZone {
		try {
			return new DateTimeZone($family['timezone'] ?: 'Europe/Berlin');
		} catch (Throwable) {
			return new DateTimeZone('Europe/Berlin');
		}
	}

	public function voteDeadline(array $family, int $year, int $week): DateTimeImmutable {
		return WeekHelper::voteDeadline($year, $week, $family['voteWeekday'], $family['voteTime'], $this->timezone($family));
	}

	public function isVotingOpen(array $family, int $year, int $week): bool {
		return $this->now() < $this->voteDeadline($family, $year, $week);
	}

	/** Darf die Person Vorschläge/Stimmen der Woche ändern? */
	public function canEditWeek(array $family, string $uid, int $year, int $week): bool {
		return $this->isParent($family, $uid) || $this->isVotingOpen($family, $year, $week);
	}

	public function requireEditableDay(array $family, string $uid, string $day): void {
		try {
			[$y, $w] = WeekHelper::weekOfDay($day, $this->timezone($family));
		} catch (\InvalidArgumentException $e) {
			throw new ValidationException($e->getMessage());
		}
		if (!$this->canEditWeek($family, $uid, $y, $w)) {
			throw new ForbiddenException('Der Stichtag für diese Woche ist vorbei. Jetzt können nur noch Eltern etwas ändern.');
		}
	}

	public function isShoppingOpen(array $family): bool {
		return $family['shoppingDeadline'] === null || $this->now()->getTimestamp() < $family['shoppingDeadline'];
	}

	public function serialize(array $family, string $uid, bool $withMembers = false): array {
		$out = [
			'id' => $family['id'],
			'name' => $family['name'],
			'groupId' => $family['groupId'],
			'ownerUid' => $family['ownerUid'],
			'isParent' => $this->isParent($family, $uid),
			'isOwner' => $family['ownerUid'] === $uid,
			'meals' => $family['meals'],
			'voteDeadline' => ['weekday' => $family['voteWeekday'], 'time' => $family['voteTime']],
			'timezone' => $family['timezone'],
			'shoppingDeadline' => $family['shoppingDeadline'] === null ? null : $this->iso($family['shoppingDeadline'], $family),
			'shoppingOpen' => $this->isShoppingOpen($family),
			'shoppingDay' => $family['shoppingWeekday'] === null ? null : ['weekday' => $family['shoppingWeekday'], 'time' => $family['shoppingTime'] ?? '10:00'],
			'nextShopping' => ($next = $this->nextShopping($family)) === null ? null : $this->iso($next, $family),
		];
		if ($withMembers) {
			$out['members'] = $this->members($family);
		}
		return $out;
	}

	/** Nächster Einkaufstermin aus dem festen Einkaufstag (z. B. jeden Samstag 10:00) */
	public function nextShopping(array $family): ?DateTimeImmutable {
		if ($family['shoppingWeekday'] === null) {
			return null;
		}
		[$h, $m] = WeekHelper::parseTime($family['shoppingTime'] ?? '10:00');
		return WeekHelper::nextOccurrence($family['shoppingWeekday'], $h, $m, $this->now(), $this->timezone($family));
	}

	public function setDisplayToken(int $familyId, ?string $token): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_families')
			->set('display_token', $qb->createNamedParameter($token))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function findByDisplayToken(string $token): ?array {
		if (strlen($token) < 24) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_families')->where($qb->expr()->eq('display_token', $qb->createNamedParameter($token)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		if (!$row || !hash_equals((string)$row['display_token'], $token)) {
			return null;
		}
		return $this->hydrate($row);
	}

	public function iso(int|DateTimeImmutable $ts, array $family): string {
		$d = $ts instanceof DateTimeImmutable ? $ts : (new DateTimeImmutable('@' . $ts));
		return $d->setTimezone($this->timezone($family))->format(DATE_ATOM);
	}

	private function hydrate(array $row): array {
		$meals = json_decode((string)($row['meals'] ?? ''), true);
		$parents = json_decode((string)($row['parents'] ?? ''), true);
		return [
			'id' => (int)$row['id'],
			'groupId' => (string)$row['group_id'],
			'name' => (string)$row['name'],
			'ownerUid' => (string)$row['owner_uid'],
			'parents' => is_array($parents) ? array_values(array_map('strval', $parents)) : [],
			'meals' => is_array($meals) && $meals !== [] ? array_values(array_map('strval', $meals)) : self::DEFAULT_MEALS,
			'voteWeekday' => (int)$row['vote_weekday'],
			'voteTime' => (string)$row['vote_time'],
			'timezone' => (string)$row['timezone'],
			'shoppingDeadline' => $row['shopping_deadline'] === null ? null : (int)$row['shopping_deadline'],
			'cookbookUid' => $row['cookbook_uid'] === null || $row['cookbook_uid'] === '' ? (string)$row['owner_uid'] : (string)$row['cookbook_uid'],
			'cookbookFolder' => $row['cookbook_folder'] === null || $row['cookbook_folder'] === '' ? null : (string)$row['cookbook_folder'],
			'shoppingWeekday' => isset($row['shopping_weekday']) && $row['shopping_weekday'] !== null ? (int)$row['shopping_weekday'] : null,
			'shoppingTime' => isset($row['shopping_time']) && $row['shopping_time'] !== null && $row['shopping_time'] !== '' ? (string)$row['shopping_time'] : null,
			'displayToken' => isset($row['display_token']) && $row['display_token'] !== '' ? $row['display_token'] : null,
		];
	}

	private function cleanName(string $name): string {
		$name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
		if ($name === '') {
			throw new ValidationException('Name darf nicht leer sein');
		}
		return mb_substr($name, 0, 128);
	}

	private function cleanMeals(mixed $meals): array {
		if (!is_array($meals)) {
			throw new ValidationException('Mahlzeiten müssen eine Liste sein');
		}
		$out = [];
		foreach ($meals as $m) {
			$m = trim((string)$m);
			if ($m !== '') {
				$out[] = mb_substr($m, 0, 40);
			}
		}
		if (count($out) < 1 || count($out) > self::MAX_MEALS) {
			throw new ValidationException('Es braucht 1 bis ' . self::MAX_MEALS . ' Mahlzeiten pro Tag');
		}
		return $out;
	}

	private function userTimezone(string $uid): string {
		$tz = $this->config->getUserValue($uid, 'core', 'timezone', '');
		if ($tz === '') {
			$tz = (string)$this->config->getSystemValue('default_timezone', 'Europe/Berlin');
		}
		if ($tz === 'UTC' || !in_array($tz, DateTimeZone::listIdentifiers(), true)) {
			$tz = 'Europe/Berlin';
		}
		return $tz;
	}
}
