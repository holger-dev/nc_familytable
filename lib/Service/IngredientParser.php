<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

/**
 * Zerlegt Zutatenzeilen aus Cookbook-Rezepten („1 l Milch“, „200g Mehl“,
 * „1/2 TL Salz“, „2-3 Zwiebeln, gehackt“) in Menge, Einheit, Name und Notiz.
 * Reine Hilfsklasse ohne Nextcloud-Abhängigkeiten.
 */
class IngredientParser {

	/** Bekannte Einheiten (klein geschrieben) => Anzeigeform */
	private const UNITS = [
		'g' => 'g', 'gr' => 'g', 'gramm' => 'g',
		'kg' => 'kg', 'kilo' => 'kg', 'kilogramm' => 'kg',
		'mg' => 'mg',
		'l' => 'l', 'liter' => 'l', 'ltr' => 'l',
		'ml' => 'ml', 'milliliter' => 'ml', 'cl' => 'cl', 'dl' => 'dl',
		'el' => 'EL', 'essl' => 'EL', 'esslöffel' => 'EL', 'tbsp' => 'EL',
		'tl' => 'TL', 'teel' => 'TL', 'teelöffel' => 'TL', 'tsp' => 'TL',
		'msp' => 'Msp',
		'prise' => 'Prise', 'prisen' => 'Prise',
		'stück' => 'Stück', 'stk' => 'Stück', 'st' => 'Stück',
		'becher' => 'Becher',
		'dose' => 'Dose', 'dosen' => 'Dose',
		'pck' => 'Pck.', 'pkg' => 'Pck.', 'päckchen' => 'Pck.', 'packung' => 'Pck.', 'packungen' => 'Pck.', 'pk' => 'Pck.',
		'bund' => 'Bund',
		'zehe' => 'Zehe', 'zehen' => 'Zehe',
		'scheibe' => 'Scheibe', 'scheiben' => 'Scheibe',
		'tasse' => 'Tasse', 'tassen' => 'Tasse', 'cup' => 'Tasse', 'cups' => 'Tasse',
		'glas' => 'Glas', 'gläser' => 'Glas',
		'handvoll' => 'Handvoll',
		'flasche' => 'Flasche', 'flaschen' => 'Flasche',
		'würfel' => 'Würfel',
		'kopf' => 'Kopf', 'köpfe' => 'Kopf',
		'stange' => 'Stange', 'stangen' => 'Stange',
		'zweig' => 'Zweig', 'zweige' => 'Zweig',
		'blatt' => 'Blatt', 'blätter' => 'Blatt',
		'tropfen' => 'Tropfen',
		'schuss' => 'Schuss',
		'netz' => 'Netz',
	];

	private const FRACTIONS = [
		'½' => 0.5, '¼' => 0.25, '¾' => 0.75, '⅓' => 1 / 3, '⅔' => 2 / 3,
		'⅛' => 0.125, '⅕' => 0.2, '⅙' => 1 / 6,
	];

	/**
	 * @return array{name: string, quantity: ?float, unit: ?string, note: ?string, raw: string}
	 */
	public static function parse(string $line): array {
		$raw = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
		$rest = $raw;
		$quantity = null;
		$unit = null;

		$frac = implode('', array_keys(self::FRACTIONS));
		$num = '(?:\d+\s+\d+\/\d+|\d+\/\d+|\d+(?:[.,]\d+)?(?:\s*[' . $frac . '])?|[' . $frac . '])';
		if (preg_match('/^(' . $num . ')(?:\s*(?:-|–|bis|to)\s*(' . $num . '))?\s*(.*)$/u', $rest, $m)) {
			$a = self::toNumber($m[1]);
			$b = $m[2] !== '' ? self::toNumber($m[2]) : null;
			if ($a !== null) {
				// Bei Spannen („2-3 Zwiebeln“) wird die größere Menge eingekauft.
				$quantity = $b !== null ? max($a, $b) : $a;
				$rest = $m[3];
			}
		}

		if ($quantity !== null && $rest !== '') {
			if (preg_match('/^([\p{L}]+)\.?(?:\s+|$)(.*)$/u', $rest, $m)) {
				$key = mb_strtolower($m[1]);
				$known = self::UNITS[$key] ?? Units::lookup($key);
				// „2 chili di patate“ sind Kilo, „2 Chili“ sind Schoten
				if ($key === 'chili' && preg_match('/^di\s/iu', $m[2])) {
					$known = 'kg';
				}
				if (in_array($key, ['etto', 'etti', 'hg'], true) && $m[2] !== '') {
					$known = 'g';
					$quantity *= 100;
				}
				if ($known !== null && $m[2] !== '') {
					$unit = $known;
					// „200 g di farina“, „1 cucchiaio d'olio“, „2 cups of milk“
					$rest = preg_replace('/^(?:(?:di|del|dello|della|dei|degli|delle|of)\s+|(?:d|dell)[\'’]\s*)(?=\S)/iu', '', $m[2]) ?? $m[2];
				}
			}
		}

		$rest = trim($rest);
		$rest = preg_replace('/^(von|vom|an)\s+/iu', '', $rest) ?? $rest;
		$note = null;
		$cut = mb_strpos($rest, ',');
		if ($cut !== false) {
			$note = trim(mb_substr($rest, $cut + 1));
			$rest = trim(mb_substr($rest, 0, $cut));
		}
		if (preg_match('/^(.*?)\s*\(([^)]*)\)\s*$/u', $rest, $m) && $m[1] !== '') {
			$rest = $m[1];
			$note = trim($m[2] . ($note ? ', ' . $note : ''));
		}
		// „sale q.b.“ (quanto basta)
		if (preg_match('/^(.+?)\s+(q\.?\s?b\.?)$/iu', $rest, $m)) {
			$rest = $m[1];
			$note = 'q.b.' . ($note ? ', ' . $note : '');
		}
		if ($rest === '') {
			$rest = $raw;
			$quantity = null;
			$unit = null;
		}

		return [
			'name' => mb_substr($rest, 0, 255),
			'quantity' => $quantity,
			'unit' => $unit,
			'note' => ($note === null || $note === '') ? null : mb_substr($note, 0, 255),
			'raw' => $raw,
		];
	}

	public static function toNumber(string $s): ?float {
		$s = trim($s);
		if ($s === '') {
			return null;
		}
		if (isset(self::FRACTIONS[$s])) {
			return self::FRACTIONS[$s];
		}
		if (preg_match('/^(\d+)\s+(\d+)\/(\d+)$/', $s, $m) && (int)$m[3] !== 0) {
			return (int)$m[1] + (int)$m[2] / (int)$m[3];
		}
		if (preg_match('/^(\d+)\/(\d+)$/', $s, $m) && (int)$m[2] !== 0) {
			return (int)$m[1] / (int)$m[2];
		}
		foreach (self::FRACTIONS as $f => $v) {
			if (str_ends_with($s, $f)) {
				$base = trim(mb_substr($s, 0, -1));
				return ($base === '' ? 0 : (float)str_replace(',', '.', $base)) + $v;
			}
		}
		if (preg_match('/^\d+(?:[.,]\d+)?$/', $s)) {
			return (float)str_replace(',', '.', $s);
		}
		return null;
	}

	/** Deutsche Zahlendarstellung ohne überflüssige Nachkommastellen: 0,5 / 1 / 1,25 */
	public static function formatNumber(float $n): string {
		$s = number_format($n, 2, ',', '');
		return rtrim(rtrim($s, '0'), ',');
	}
}
