<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

/**
 * Italienische und englische Einheiten. Gespeichert und über die API ausgegeben wird immer
 * die deutsche Form („2 confezioni“ → „Pck.“), damit sich Mengen auch in Familien mit
 * mehreren Sprachen zusammenrechnen lassen. Übersetzt wird erst bei der Anzeige (l10n/).
 * Reine Hilfsklasse ohne Nextcloud-Abhängigkeiten.
 */
class Units {
	/** Wort (klein, ohne Punkt am Ende) => gespeicherte Form */
	private const FOREIGN = [
		'cucchiaio' => 'EL', 'cucchiai' => 'EL', 'cucch' => 'EL', 'tablespoon' => 'EL', 'tablespoons' => 'EL', 'tbsp' => 'EL', 'tbsps' => 'EL',
		'cucchiaino' => 'TL', 'cucchiaini' => 'TL', 'teaspoon' => 'TL', 'teaspoons' => 'TL', 'tsp' => 'TL', 'tsps' => 'TL',
		'punta di coltello' => 'Msp', 'punte di coltello' => 'Msp', 'knife tip' => 'Msp', 'knife tips' => 'Msp',
		'pizzico' => 'Prise', 'pizzichi' => 'Prise', 'pinch' => 'Prise', 'pinches' => 'Prise',
		'pz' => 'Stück', 'pezzo' => 'Stück', 'pezzi' => 'Stück', 'pc' => 'Stück', 'pcs' => 'Stück', 'piece' => 'Stück', 'pieces' => 'Stück',
		'vasetto' => 'Becher', 'vasetti' => 'Becher', 'tub' => 'Becher', 'tubs' => 'Becher', 'pot' => 'Becher', 'pots' => 'Becher',
		'lattina' => 'Dose', 'lattine' => 'Dose', 'scatola' => 'Dose', 'scatole' => 'Dose', 'scatoletta' => 'Dose', 'scatolette' => 'Dose', 'can' => 'Dose', 'cans' => 'Dose', 'tin' => 'Dose', 'tins' => 'Dose',
		'conf' => 'Pck.', 'confezione' => 'Pck.', 'confezioni' => 'Pck.', 'pacco' => 'Pck.', 'pacchi' => 'Pck.', 'pacchetto' => 'Pck.', 'pacchetti' => 'Pck.', 'bustina' => 'Pck.', 'bustine' => 'Pck.', 'pack' => 'Pck.', 'packs' => 'Pck.', 'packet' => 'Pck.', 'packets' => 'Pck.', 'package' => 'Pck.', 'packages' => 'Pck.', 'pkgs' => 'Pck.',
		'mazzo' => 'Bund', 'mazzi' => 'Bund', 'mazzetto' => 'Bund', 'mazzetti' => 'Bund', 'bunch' => 'Bund', 'bunches' => 'Bund',
		'spicchio' => 'Zehe', 'spicchi' => 'Zehe', 'clove' => 'Zehe', 'cloves' => 'Zehe',
		'fetta' => 'Scheibe', 'fette' => 'Scheibe', 'fettina' => 'Scheibe', 'fettine' => 'Scheibe', 'slice' => 'Scheibe', 'slices' => 'Scheibe',
		'tazza' => 'Tasse', 'tazze' => 'Tasse', 'cup' => 'Tasse', 'cups' => 'Tasse',
		'barattolo' => 'Glas', 'barattoli' => 'Glas', 'jar' => 'Glas', 'jars' => 'Glas',
		'manciata' => 'Handvoll', 'manciate' => 'Handvoll', 'handful' => 'Handvoll', 'handfuls' => 'Handvoll',
		'bottiglia' => 'Flasche', 'bottiglie' => 'Flasche', 'bott' => 'Flasche', 'bottle' => 'Flasche', 'bottles' => 'Flasche',
		'cubetto' => 'Würfel', 'cubetti' => 'Würfel', 'cube' => 'Würfel', 'cubes' => 'Würfel',
		'cespo' => 'Kopf', 'cespi' => 'Kopf', 'testa' => 'Kopf', 'teste' => 'Kopf', 'head' => 'Kopf', 'heads' => 'Kopf',
		'gambo' => 'Stange', 'gambi' => 'Stange', 'stalk' => 'Stange', 'stalks' => 'Stange', 'stick' => 'Stange', 'sticks' => 'Stange',
		'rametto' => 'Zweig', 'rametti' => 'Zweig', 'sprig' => 'Zweig', 'sprigs' => 'Zweig',
		'foglia' => 'Blatt', 'foglie' => 'Blatt', 'leaf' => 'Blatt', 'leaves' => 'Blatt',
		'goccia' => 'Tropfen', 'gocce' => 'Tropfen', 'drop' => 'Tropfen', 'drops' => 'Tropfen',
		'goccio' => 'Schuss', 'gocci' => 'Schuss', 'dash' => 'Schuss', 'dashes' => 'Schuss', 'splash' => 'Schuss',
		'rete' => 'Netz', 'reti' => 'Netz', 'retina' => 'Netz', 'retine' => 'Netz', 'net' => 'Netz', 'nets' => 'Netz',
		'busta' => 'Tüte', 'buste' => 'Tüte', 'sacchetto' => 'Tüte', 'sacchetti' => 'Tüte', 'bag' => 'Tüte', 'bags' => 'Tüte',
		'cassa' => 'Kiste', 'casse' => 'Kiste', 'cassetta' => 'Kiste', 'cassette' => 'Kiste', 'crate' => 'Kiste', 'crates' => 'Kiste',
		'rotolo' => 'Rolle', 'rotoli' => 'Rolle', 'roll' => 'Rolle', 'rolls' => 'Rolle',
		'grammo' => 'g', 'grammi' => 'g', 'gram' => 'g', 'grams' => 'g',
		'chilo' => 'kg', 'chilogrammo' => 'kg', 'chilogrammi' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg',
		'litro' => 'l', 'litri' => 'l', 'litre' => 'l', 'litres' => 'l', 'liters' => 'l',
		'millilitro' => 'ml', 'millilitri' => 'ml', 'millilitre' => 'ml', 'millilitres' => 'ml', 'milliliters' => 'ml',
		'oz' => 'oz', 'ounce' => 'oz', 'ounces' => 'oz', 'lb' => 'lb', 'lbs' => 'lb', 'pound' => 'lb', 'pounds' => 'lb',
	];

	/** Gespeicherte Form einer italienischen oder englischen Einheit, sonst null */
	public static function lookup(string $word): ?string {
		return self::FOREIGN[mb_strtolower(rtrim(trim($word), '.'))] ?? null;
	}

	/** Eingegebene Einheit vereinheitlichen; Unbekanntes und Deutsches bleibt, wie es ist */
	public static function canonical(string $unit): string {
		return self::lookup($unit) ?? $unit;
	}
}
