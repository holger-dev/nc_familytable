<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Merkt sich pro Familie, was wie oft und wann zuletzt auf die Einkaufsliste kam,
 * und schlägt daraus (plus Katalog) Artikel für die Schnelleingabe vor.
 *
 * Gewichtung: Häufigkeit mit Halbwertszeit von 30 Tagen. Wer jede Woche Milch
 * kauft, hat Milch oben; was vor einem halben Jahr zweimal gekauft wurde, sinkt ab.
 */
class UsageService {
	private const HALF_LIFE_DAYS = 30.0;

	public function __construct(
		private IDBConnection $db,
		private FamilyService $families,
		private IL10N $l,
	) {
	}

	public function record(int $familyId, string $name, ?float $quantity, ?string $unit): void {
		$key = mb_substr(Catalog::key($name), 0, 191);
		if ($key === '') {
			return;
		}
		$now = $this->families->now()->getTimestamp();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ft_usage')
			->set('use_count', $qb->createFunction('use_count + 1'))
			->set('last_used', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->set('name', $qb->createNamedParameter(mb_substr(trim($name), 0, 255)));
		if ($quantity !== null) {
			// Letzte bekannte Menge behalten, wenn diesmal keine angegeben ist
			$qb->set('quantity', $qb->createNamedParameter($quantity))
				->set('unit', $qb->createNamedParameter($unit));
		}
		$qb->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('name_key', $qb->createNamedParameter($key)));
		if ($qb->executeStatement() > 0) {
			return;
		}
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ft_usage')->values([
				'family_id' => $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT),
				'name_key' => $qb->createNamedParameter($key),
				'name' => $qb->createNamedParameter(mb_substr(trim($name), 0, 255)),
				'quantity' => $qb->createNamedParameter($quantity),
				'unit' => $qb->createNamedParameter($unit),
				'use_count' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'last_used' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
			$qb->executeStatement();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
		}
	}

	/** Rohdaten des Gedächtnisses (für Apps, die selbst sortieren wollen) */
	public function list(array $family, int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_usage')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($family['id'], IQueryBuilder::PARAM_INT)))
			->orderBy('last_used', 'DESC')
			->setMaxResults(max(1, min(1000, $limit)));
		$res = $qb->executeQuery();
		$out = [];
		while ($row = $res->fetch()) {
			$class = Catalog::classify((string)$row['name']);
			$out[] = [
				'name' => (string)$row['name'],
				'icon' => $class['icon'],
				'category' => $class['category'],
				'count' => (int)$row['use_count'],
				'lastUsed' => $this->families->iso((int)$row['last_used'], $family),
				'quantity' => $row['quantity'] === null ? null : round((float)$row['quantity'], 3),
				'unit' => $row['unit'] ?: null,
			];
		}
		$res->closeCursor();
		return $out;
	}

	/** Eintrag aus dem Gedächtnis löschen (z. B. Tippfehler) */
	public function forget(int $familyId, string $name): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ft_usage')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('name_key', $qb->createNamedParameter(mb_substr(Catalog::key($name), 0, 191))));
		return $qb->executeStatement() > 0;
	}

	/**
	 * Vorschläge für die Schnelleingabe.
	 * Ohne Suchtext: die meistgenutzten Artikel der Familie, aufgefüllt mit beliebten Katalogartikeln.
	 * Mit Suchtext: passende Artikel aus Gedächtnis und Katalog; Bekanntes zuerst.
	 *
	 * @param array<string,int> $onList name_key => Artikel-ID der offenen Artikel
	 */
	public function suggest(int $familyId, string $query, int $limit, array $onList = []): array {
		$limit = max(1, min(100, $limit));
		$now = $this->families->now()->getTimestamp();
		$q = Catalog::key($query);
		$lang = Catalog::language($this->l->getLanguageCode());

		$candidates = [];
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ft_usage')
			->where($qb->expr()->eq('family_id', $qb->createNamedParameter($familyId, IQueryBuilder::PARAM_INT)))
			->orderBy('last_used', 'DESC')
			->setMaxResults(1000);
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$ageDays = max(0, $now - (int)$row['last_used']) / 86400;
			$score = (int)$row['use_count'] * (0.5 ** ($ageDays / self::HALF_LIFE_DAYS));
			$cat = Catalog::find((string)$row['name'], $lang);
			$class = Catalog::classify((string)$row['name']);
			$candidates[(string)$row['name_key']] = [
				'name' => (string)$row['name'],
				'icon' => $class['icon'],
				'category' => $class['category'],
				'quantity' => $row['quantity'] === null ? null : round((float)$row['quantity'], 3),
				'unit' => $row['unit'] ?: ($cat[3] ?? null),
				'useCount' => (int)$row['use_count'],
				'lastUsed' => (int)$row['last_used'],
				'source' => 'history',
				'_aliases' => $cat[4] ?? [],
				'_score' => $score,
				'_rank' => 1000,
			];
		}
		$res->closeCursor();

		foreach (Catalog::all($lang) as $item) {
			$key = Catalog::key($item['name']);
			if (isset($candidates[$key])) {
				$candidates[$key]['_rank'] = $item['rank'];
				continue;
			}
			$candidates[$key] = [
				'name' => $item['name'],
				'icon' => $item['icon'],
				'category' => $item['category'],
				'quantity' => null,
				'unit' => $item['unit'],
				'useCount' => 0,
				'lastUsed' => null,
				'source' => 'catalog',
				'_aliases' => $item['aliases'],
				'_score' => 0.0,
				'_rank' => $item['rank'],
			];
		}

		// Suchwörter des Katalogs als eigene Vorschläge („spag“ → „Spaghetti“ statt „Nudeln“)
		if ($q !== '') {
			foreach (Catalog::all($lang) as $item) {
				$nameKey = Catalog::key($item['name']);
				foreach ($item['aliases'] as $alias) {
					// Schreibvarianten („Broccoli“ zu „Brokkoli“) nicht zusätzlich zeigen
					if (levenshtein($nameKey, Catalog::key($alias)) <= 2) {
						continue;
					}
					$key = Catalog::key($alias);
					// Einzahl-Varianten („Tomate“ zu „Tomaten“) nicht doppelt zeigen
					if (isset($candidates[$key]) || str_starts_with(Catalog::key($item['name']), $key) || Catalog::matchScore($alias, $q) < 2) {
						continue;
					}
					$candidates[$key] = [
						'name' => $lang === 'de' ? mb_convert_case($alias, MB_CASE_TITLE) : mb_strtoupper(mb_substr($alias, 0, 1)) . mb_substr($alias, 1),
						'icon' => $item['icon'],
						'category' => $item['category'],
						'quantity' => null,
						'unit' => $item['unit'],
						'useCount' => 0,
						'lastUsed' => null,
						'source' => 'catalog',
						'_aliases' => [],
						'_score' => 0.0,
						'_rank' => 500 + $item['rank'],
					];
				}
			}
		}

		$list = [];
		foreach ($candidates as $key => $c) {
			$match = Catalog::matchScore($c['name'], $q, $c['source'] === 'history' ? $c['_aliases'] : []);
			if ($match === 0) {
				continue;
			}
			if ($q === '' && $c['source'] === 'catalog' && $c['_rank'] >= 40) {
				// Leere Suche: nur die bekanntesten Katalogartikel als Auffüllung
				continue;
			}
			$c['_match'] = $match;
			$c['onList'] = $onList[$key] ?? null;
			$list[] = $c;
		}
		usort($list, function ($a, $b) {
			$known = fn ($c) => $c['source'] === 'history' ? 1 : 0;
			return ($b['_match'] <=> $a['_match'])
				?: ($known($b) <=> $known($a))
				?: ($b['_score'] <=> $a['_score'])
				?: ($a['_rank'] <=> $b['_rank'])
				?: (mb_strlen($a['name']) <=> mb_strlen($b['name']));
		});
		$list = array_slice($list, 0, $limit);
		return array_map(function ($c) {
			unset($c['_aliases'], $c['_score'], $c['_rank'], $c['_match']);
			return $c;
		}, $list);
	}
}
