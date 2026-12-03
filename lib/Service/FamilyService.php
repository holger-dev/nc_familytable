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
use OCP\Security\IHasher;
use Throwable;

/**
 * Familien, Mitglieder, Rechte, Stichtage und Zeitzone.
 * Mitglieder verwaltet Familytable selbst (ft_members). Eine Nextcloud-Gruppe ist
 * optional: Beim Anlegen und auf Wunsch werden ihre Mitglieder übernommen.
 */
class FamilyService {
	public const DEFAULT_MEALS = ['Mittagessen', 'Abendessen'];
	public const MAX_MEALS = 6;

	/** @var array<int, string[]> family_id => uids (Cache pro Request) */
	private array $memberCache = [];
	/** @var array<int, array<string, string>> */
	private array $nicknameCache = [];

	public function __construct(
		private IDBConnection $db,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private IConfig $config,
		private ITimeFactory $time,
		private IHasher $hasher,
	) {
	}

	public function now(): DateTimeImmutable {
		return $this->time->now();
	}

	/** Familien, in denen die Person Mitglied ist */
	public function listForUser(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.*')->from('ft_families', 'f')
			->innerJoin('f', 'ft_members', 'm', $qb->expr()->eq('m.family_id', 'f.id'))
			->where($qb->expr()->eq('m.uid', $qb->createNamedParameter($uid)))
			->orderBy('f.name')->addOrderBy('f.id');
		$res = $qb->executeQuery();
		$result = [];
		while ($row = $res->fetch()) {
			$result[] = $this->hydrate($row);
		}
		$res->closeCursor();
		usort($result, fn ($a, $b) => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);
		return $result;
	}

	/** Gruppen der Person, aus denen noch keine Familie angelegt wurde */
	public function availableGroups(string $uid): array {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('group_id')->from('ft_families')->where($qb->expr()->isNotNull('group_id'));
		$res = $qb->executeQuery();
		$used = array_map('strval', $res->fetchAll(\PDO::FETCH_COLUMN));
		$res->closeCursor();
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
		return $uid !== '' && in_array($uid, $this->memberUids((int)$family['id']), true);
	}

	/** @return string[] */
	public function memberUids(int $familyId): array {
		if (!isset($this->memberCache[$familyId])) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('uid')->from('ft_members')
				->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)))
				->orderBy('id');
			$res = $qb->executeQuery();
			$this->memberCache[$familyId] = array_map('strval', $res->fetchAll(\PDO::FETCH_COLUMN));
			$res->closeCursor();
		}
		return $this->memberCache[$familyId];
	}

	public function isParent(array $family, string $uid): bool {
		return $uid === $family['ownerUid'] || in_array($uid, $family['parents'], true);
	}

	/**
	 * Familie anlegen: mit Nextcloud-Gruppe (deren Mitglieder werden übernommen)
	 * oder ohne Gruppe, nur mit Namen (dann ist zunächst nur die anlegende Person dabei).
	 */
	public function create(string $uid, ?string $groupId, ?string $name): array {
		$groupId = $groupId === null || trim($groupId) === '' ? null : $groupId;
		$group = null;
		if ($groupId !== null) {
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
		} else {
			$name = $this->cleanName((string)$name);
		}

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
		$familyId = $qb->getLastInsertId();
		$this->insertMember($familyId, $uid);
		if ($group !== null) {
			foreach ($group->getUsers() as $user) {
				$this->insertMember($familyId, $user->getUID());
			}
		}
		return $this->find($familyId);
	}

	/** Nextcloud-Konto als Mitglied aufnehmen (Eltern) */
	public function addMember(int $familyId, string $uid, string $newUid, bool $isParent = false): array {
		$family = $this->requireParent($familyId, $uid);
		if ($this->userManager->get($newUid) === null) {
			throw new NotFoundException('Dieses Nextcloud-Konto gibt es nicht');
		}
		$this->insertMember($familyId, $newUid);
		if ($isParent && !$this->isParent($family, $newUid)) {
			$this->storeParents($familyId, array_merge($family['parents'], [$newUid]));
		}
		return $this->find($familyId);
	}

	/** Mitglied entfernen: Eltern alle (außer der anlegenden Person), jede Person sich selbst („Familie verlassen“) */
	public function removeMember(int $familyId, string $uid, string $removeUid): array {
		$family = $this->requireMember($familyId, $uid);
		if ($removeUid !== $uid && !$this->isParent($family, $uid)) {
			throw new ForbiddenException('Nur Eltern können Mitglieder entfernen');
		}
		if ($removeUid === $family['ownerUid']) {
			throw new ForbiddenException('Wer die Familie angelegt hat, bleibt immer Mitglied');
		}
		if (!$this->isMember($family, $removeUid)) {
			throw new NotFoundException('Diese Person gehört nicht zur Familie');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_members')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($removeUid)));
		$qb->executeStatement();
		unset($this->memberCache[$familyId]);
		if (in_array($removeUid, $family['parents'], true)) {
			$this->storeParents($familyId, array_diff($family['parents'], [$removeUid]));
		}
		return $this->find($familyId);
	}

	/** Mitglieder einer Nextcloud-Gruppe übernehmen (Eltern); ohne groupId die verknüpfte Gruppe */
	public function importGroup(int $familyId, string $uid, ?string $groupId): array {
		$family = $this->requireParent($familyId, $uid);
		$groupId = $groupId ?: $family['groupId'];
		$group = $groupId ? $this->groupManager->get($groupId) : null;
		if ($group === null || (!$this->groupManager->isInGroup($uid, $groupId) && $groupId !== $family['groupId'])) {
			throw new NotFoundException('Gruppe nicht gefunden');
		}
		$added = 0;
		foreach ($group->getUsers() as $user) {
			if (!$this->isMember($family, $user->getUID())) {
				$this->insertMember($familyId, $user->getUID());
				$added++;
			}
		}
		return ['added' => $added, 'family' => $this->find($familyId)];
	}

	/** Nextcloud-Konten zum Hinzufügen suchen (ohne die, die schon dabei sind) */
	public function searchUsers(array $family, string $query, int $limit = 20): array {
		$query = trim($query);
		if (mb_strlen($query) < 2) {
			return [];
		}
		$members = $this->memberUids((int)$family['id']);
		$out = [];
		foreach ($this->userManager->searchDisplayName($query, 50) as $user) {
			if (in_array($user->getUID(), $members, true) || !$user->isEnabled()) {
				continue;
			}
			$out[$user->getUID()] = ['uid' => $user->getUID(), 'displayName' => $user->getDisplayName()];
		}
		$exact = $this->userManager->get($query);
		if ($exact !== null && !in_array($exact->getUID(), $members, true) && $exact->isEnabled()) {
			$out = [$exact->getUID() => ['uid' => $exact->getUID(), 'displayName' => $exact->getDisplayName()]] + $out;
		}
		return array_slice(array_values($out), 0, max(1, min(50, $limit)));
	}

	private function insertMember(int $familyId, string $uid): void {
		if (in_array($uid, $this->memberUids($familyId), true)) {
			return;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ft_members')->values([
				'family_id' => $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT),
				'uid' => $qb->createNamedParameter($uid),
				'created_at' => $qb->createNamedParameter($this->now()->getTimestamp(), IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
		} catch (\OCP\DB\Exception $e) {
			if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
		unset($this->memberCache[$familyId]);
	}

	private function storeParents(int $familyId, array $uids): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_families')
			->set('parents', $qb->createNamedParameter(json_encode(array_values(array_unique(array_map('strval', $uids))))))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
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
		$this->storeParents($familyId, $clean);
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
			foreach (['ft_proposals', 'ft_decisions', 'ft_items', 'ft_usage', 'ft_members'] as $table) {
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
		$out = [];
		foreach ($this->memberUids((int)$family['id']) as $uid) {
			$user = $this->userManager->get($uid);
			if ($user === null) {
				continue; // Konto gelöscht
			}
			$out[] = [
				'uid' => $uid,
				'displayName' => $user->getDisplayName(),
				'isParent' => $this->isParent($family, $uid),
				'isOwner' => $uid === $family['ownerUid'],
				'nickname' => $this->nicknames((int)$family['id'])[$uid] ?? null,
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

	/**
	 * Einstellungen der Kühlschrank-Anzeige (Eltern): PIN (4–8 Ziffern, null = keine)
	 * und „nur anzeigen“. Eine neue PIN meldet alle Tablets ab.
	 */
	public function setDisplaySettings(int $familyId, string $uid, array $data): array {
		$this->requireParent($familyId, $uid);
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_families')->where($qb->expr()->eq('id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)));
		$changed = false;
		if (array_key_exists('pin', $data)) {
			$pin = $data['pin'] === null ? '' : trim((string)$data['pin']);
			if ($pin !== '' && !preg_match('/^\d{4,8}$/', $pin)) {
				throw new ValidationException('Die PIN muss aus 4 bis 8 Ziffern bestehen');
			}
			$qb->set('display_pin', $qb->createNamedParameter($pin === '' ? null : $this->hasher->hash($pin)));
			$changed = true;
		}
		if (array_key_exists('readonly', $data)) {
			$qb->set('display_readonly', $qb->createNamedParameter(filter_var($data['readonly'], FILTER_VALIDATE_BOOLEAN), IQueryBuilder::PARAM_BOOL));
			$changed = true;
		}
		if ($changed) {
			$qb->executeStatement();
		}
		return $this->find($familyId);
	}

	public function checkDisplayPin(array $family, string $pin): bool {
		return $family['displayPin'] !== null && $pin !== '' && $this->hasher->verify($pin, $family['displayPin']);
	}

	/**
	 * Schlüssel, den sich das Tablet nach richtiger PIN merkt. Hängt an Link und PIN:
	 * neuer Link oder neue PIN = alle Tablets müssen die PIN neu eingeben.
	 */
	public function displayKey(array $family): string {
		return hash_hmac('sha256', 'display|' . $family['displayToken'] . '|' . $family['displayPin'], (string)$this->config->getSystemValueString('secret', ''));
	}

	/** Spitzname eines Mitglieds für die Kühlschrank-Anzeige (Eltern, oder die Person selbst) */
	public function setNickname(int $familyId, string $uid, string $memberUid, ?string $nickname): array {
		$family = $this->requireMember($familyId, $uid);
		if ($memberUid !== $uid && !$this->isParent($family, $uid)) {
			throw new ForbiddenException('Nur Eltern können Spitznamen anderer ändern');
		}
		if (!$this->isMember($family, $memberUid)) {
			throw new NotFoundException('Diese Person gehört nicht zur Familie');
		}
		$nickname = $nickname === null ? '' : mb_substr(trim(preg_replace('/\s+/u', ' ', $nickname) ?? ''), 0, 32);
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_members')
			->set('nickname', $qb->createNamedParameter($nickname === '' ? null : $nickname))
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($memberUid)));
		$qb->executeStatement();
		$this->nicknameCache = [];
		return $this->find($familyId);
	}

	/** @return array<string, string> uid => Spitzname */
	public function nicknames(int $familyId): array {
		if (!isset($this->nicknameCache[$familyId])) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('uid', 'nickname')->from('ft_members')
				->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->isNotNull('nickname'));
			$res = $qb->executeQuery();
			$out = [];
			while ($row = $res->fetch()) {
				if ($row['nickname'] !== '') {
					$out[(string)$row['uid']] = (string)$row['nickname'];
				}
			}
			$res->closeCursor();
			$this->nicknameCache[$familyId] = $out;
		}
		return $this->nicknameCache[$familyId];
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
			'groupId' => $row['group_id'] === null || $row['group_id'] === '' ? null : (string)$row['group_id'],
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
			'displayPin' => isset($row['display_pin']) && $row['display_pin'] !== '' ? (string)$row['display_pin'] : null,
			'displayReadonly' => !empty($row['display_readonly']),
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
