<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use OCA\Familytable\Exception\ValidationException;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Anbindung an die Nextcloud-App „Groceries“ (github.com/kammarc/nextcloud-groceries)
 * über deren PHP-Schnittstelle für andere Apps (OCA\Groceries\Public\IShoppingListService).
 * Keine harte Abhängigkeit: Ist Groceries nicht installiert, ist alles hier einfach aus.
 */
class GroceriesService {
	private const API = 'OCA\\Groceries\\Public\\IShoppingListService';
	private const LINE = 'OCA\\Groceries\\Public\\ItemLine';
	public const SOURCE = 'familytable';

	public function __construct(
		private IAppManager $appManager,
		private IUserManager $userManager,
		private LoggerInterface $logger,
		private IL10N $l,
	) {
	}

	/** Ist Groceries für diese Person installiert und aktiviert? */
	public function available(string $uid): bool {
		if (!interface_exists(self::API) || !class_exists(self::LINE)) {
			return false;
		}
		$user = $this->userManager->get($uid);
		return $user !== null && $this->appManager->isEnabledForUser('groceries', $user);
	}

	/**
	 * Listen, in die die Person schreiben darf.
	 *
	 * @return list<array{id:int, name:string, icon:?string, openCount:int}>
	 */
	public function lists(string $uid): array {
		if (!$this->available($uid)) {
			return [];
		}
		try {
			return array_map(fn (array $l) => [
				'id' => (int)$l['id'],
				'name' => (string)$l['name'],
				'icon' => $l['icon'] ?? null,
				'openCount' => (int)($l['openCount'] ?? 0),
			], $this->api()->getWritableLists($uid));
		} catch (Throwable $e) {
			$this->logger->warning('Groceries-Listen nicht lesbar: ' . $e->getMessage(), ['exception' => $e]);
			return [];
		}
	}

	public function listName(string $uid, int $listId): ?string {
		foreach ($this->lists($uid) as $l) {
			if ($l['id'] === $listId) {
				return $l['name'];
			}
		}
		return null;
	}

	/**
	 * Artikel in eine Groceries-Liste schicken. Gleiche Artikel führt Groceries zusammen.
	 *
	 * @param list<array{name:string, quantity:?float, unit:?string, note:?string}> $items
	 * @return int Anzahl angekommener Artikel (neu oder zusammengeführt)
	 */
	public function send(string $uid, int $listId, array $items, ?string $sourceRef, ?string $label): int {
		if (!$this->available($uid)) {
			throw new ValidationException($this->l->t('Groceries ist nicht verfügbar'));
		}
		$lineClass = self::LINE;
		$lines = [];
		foreach ($items as $it) {
			$qty = $it['quantity'] === null ? null
				: trim(IngredientParser::formatNumber((float)$it['quantity']) . ' ' . $this->unitLabel($it['unit'] ?? '', (float)$it['quantity']));
			$text = trim(($qty ?? '') . ' ' . $it['name']);
			$lines[] = new $lineClass($text, $it['name'], $qty, $it['note'] ?? null);
		}
		if ($lines === []) {
			return 0;
		}
		$options = ['mode' => 'merge', 'source' => self::SOURCE, 'skipStaples' => false];
		if ($sourceRef !== null) {
			$options['sourceRef'] = $sourceRef;
		}
		if ($label !== null) {
			$options['sourceLabel'] = mb_substr($label, 0, 255);
		}
		try {
			$r = $this->api()->addItems($uid, $listId, $lines, $options);
		} catch (Throwable $e) {
			$this->logger->warning('Groceries: Artikel nicht übertragen: ' . $e->getMessage(), ['exception' => $e]);
			throw new ValidationException($this->l->t('Groceries hat die Artikel nicht angenommen: %s', [$e->getMessage()]));
		}
		return (int)($r['added'] ?? 0) + (int)($r['merged'] ?? 0) + (int)($r['reopened'] ?? 0);
	}

	/** Alles entfernen, was Familytable für ein Gericht in die Liste geschickt hat */
	public function removeDish(string $uid, int $listId, int $decisionId): int {
		if (!$this->available($uid)) {
			return 0;
		}
		try {
			return $this->api()->removeBySource($uid, $listId, self::SOURCE, self::ref($decisionId));
		} catch (Throwable $e) {
			$this->logger->warning('Groceries: Gericht nicht entfernt: ' . $e->getMessage(), ['exception' => $e]);
			return 0;
		}
	}

	public static function ref(int $decisionId): string {
		return 'dish-' . $decisionId;
	}

	private function api(): object {
		return \OCP\Server::get(self::API);
	}

	/** Einheit in der Sprache der Person; ohne Übersetzung unverändert */
	private function unitLabel(string $unit, float $quantity): string {
		return $unit === '' ? '' : $this->l->n($unit, $unit, $quantity === 1.0 ? 1 : 2);
	}
}
