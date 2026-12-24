<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

/**
 * Eingebauter Artikelkatalog: gängige Lebensmittel und Haushaltsartikel mit
 * Symbol (Emoji) und Kategorie. Dient der Schnelleingabe und ordnet auch
 * freie Eingaben einem Symbol zu („Vollmilch“ → 🥛, „Apfelsaft“ → 🧃).
 * Reine Hilfsklasse ohne Nextcloud-Abhängigkeiten.
 */
class Catalog {
	public const VERSION = 2;

	/** Kategorien in Einkaufsreihenfolge: id => [Name, Symbol] */
	public const CATEGORIES = [
		'obst' => ['Obst & Gemüse', '🥦'],
		'brot' => ['Brot & Backwaren', '🥖'],
		'milch' => ['Milch & Käse', '🧀'],
		'fleisch' => ['Fleisch & Fisch', '🥩'],
		'fruehstueck' => ['Frühstück', '🍯'],
		'vorrat' => ['Vorrat & Konserven', '🥫'],
		'gewuerze' => ['Gewürze & Backen', '🧂'],
		'tk' => ['Tiefkühl', '🧊'],
		'suess' => ['Süßes & Snacks', '🍫'],
		'getraenke' => ['Getränke', '🥤'],
		'haushalt' => ['Haushalt', '🧽'],
		'drogerie' => ['Drogerie', '🧴'],
		'sonstiges' => ['Sonstiges', '🛒'],
	];

	/**
	 * [Name, Symbol, Kategorie, Standardeinheit, weitere Suchwörter]
	 * Reihenfolge innerhalb der Kategorie = Beliebtheit (für leere Suche).
	 */
	private const ITEMS = [
		// Obst & Gemüse
		['Äpfel', '🍎', 'obst', null, ['apfel']],
		['Bananen', '🍌', 'obst', null, ['banane']],
		['Tomaten', '🍅', 'obst', null, ['tomate', 'cherrytomaten']],
		['Kartoffeln', '🥔', 'obst', 'kg', ['kartoffel']],
		['Zwiebeln', '🧅', 'obst', null, ['zwiebel']],
		['Karotten', '🥕', 'obst', null, ['karotte', 'möhren', 'möhre', 'mohrrüben']],
		['Gurke', '🥒', 'obst', null, ['gurken', 'salatgurke']],
		['Paprika', '🫑', 'obst', null, ['paprikaschote']],
		['Salat', '🥬', 'obst', null, ['kopfsalat', 'eisbergsalat', 'feldsalat', 'rucola']],
		['Knoblauch', '🧄', 'obst', null, ['knoblauchzehe']],
		['Zitronen', '🍋', 'obst', null, ['zitrone', 'limette', 'limetten']],
		['Brokkoli', '🥦', 'obst', null, ['broccoli']],
		['Zucchini', '🥒', 'obst', null, []],
		['Champignons', '🍄', 'obst', 'g', ['pilze', 'pilz', 'champignon']],
		['Orangen', '🍊', 'obst', null, ['orange', 'mandarinen', 'clementinen']],
		['Weintrauben', '🍇', 'obst', null, ['trauben']],
		['Erdbeeren', '🍓', 'obst', null, ['erdbeere']],
		['Birnen', '🍐', 'obst', null, ['birne']],
		['Avocado', '🥑', 'obst', null, ['avocados']],
		['Mais', '🌽', 'obst', null, ['maiskolben']],
		['Spinat', '🥬', 'obst', 'g', ['blattspinat']],
		['Lauch', '🥬', 'obst', null, ['porree', 'frühlingszwiebeln']],
		['Blumenkohl', '🥦', 'obst', null, []],
		['Kohlrabi', '🥬', 'obst', null, []],
		['Aubergine', '🍆', 'obst', null, ['auberginen']],
		['Ingwer', '🫚', 'obst', null, []],
		['Kräuter', '🌿', 'obst', 'Bund', ['petersilie', 'schnittlauch', 'basilikum', 'dill', 'koriander', 'minze']],
		['Heidelbeeren', '🫐', 'obst', 'g', ['blaubeeren', 'beeren', 'himbeeren']],
		['Kiwi', '🥝', 'obst', null, ['kiwis']],
		['Ananas', '🍍', 'obst', null, []],
		['Melone', '🍉', 'obst', null, ['wassermelone', 'honigmelone']],
		['Pfirsiche', '🍑', 'obst', null, ['pfirsich', 'nektarinen']],
		['Kirschen', '🍒', 'obst', null, ['kirsche']],
		['Süßkartoffeln', '🍠', 'obst', null, ['süßkartoffel']],
		['Radieschen', '🌱', 'obst', 'Bund', []],
		['Sellerie', '🥬', 'obst', null, ['staudensellerie']],
		['Kürbis', '🎃', 'obst', null, ['hokkaido']],
		// Brot & Backwaren
		['Brot', '🍞', 'brot', null, ['vollkornbrot', 'mischbrot', 'graubrot']],
		['Brötchen', '🥖', 'brot', null, ['semmeln', 'schrippen', 'baguette']],
		['Toast', '🍞', 'brot', 'Pck.', ['toastbrot', 'sandwich']],
		['Brezeln', '🥨', 'brot', null, ['brezel', 'laugengebäck']],
		['Croissants', '🥐', 'brot', null, ['croissant']],
		['Wraps', '🌯', 'brot', 'Pck.', ['tortillas', 'tortilla']],
		['Kuchen', '🍰', 'brot', null, []],
		['Knäckebrot', '🍘', 'brot', 'Pck.', []],
		// Milch & Käse
		['Milch', '🥛', 'milch', 'l', ['vollmilch', 'frischmilch', 'h-milch', 'hafermilch']],
		['Butter', '🧈', 'milch', null, []],
		['Eier', '🥚', 'milch', null, ['ei']],
		['Käse', '🧀', 'milch', null, ['gouda', 'emmentaler', 'reibekäse', 'parmesan', 'feta', 'mozzarella', 'bergkäse']],
		['Joghurt', '🥣', 'milch', null, ['jogurt', 'naturjoghurt']],
		['Quark', '🥣', 'milch', 'g', ['magerquark', 'speisequark']],
		['Sahne', '🥛', 'milch', 'Becher', ['schlagsahne', 'kochsahne']],
		['Schmand', '🥣', 'milch', 'Becher', ['saure sahne', 'creme fraiche', 'crème fraîche']],
		['Frischkäse', '🧀', 'milch', null, []],
		['Margarine', '🧈', 'milch', null, []],
		['Pudding', '🍮', 'milch', null, []],
		['Kefir', '🥛', 'milch', null, ['buttermilch']],
		// Fleisch & Fisch
		['Hackfleisch', '🥩', 'fleisch', 'g', ['hack', 'rinderhack', 'gehacktes']],
		['Hähnchen', '🍗', 'fleisch', 'g', ['hähnchenbrust', 'hühnchen', 'huhn', 'chicken', 'geflügel', 'pute', 'putenbrust']],
		['Wurst', '🌭', 'fleisch', null, ['würstchen', 'bratwurst', 'wiener', 'salami', 'aufschnitt']],
		['Schinken', '🥓', 'fleisch', null, ['kochschinken']],
		['Speck', '🥓', 'fleisch', 'g', ['bacon', 'schinkenwürfel']],
		['Steak', '🥩', 'fleisch', null, ['rindfleisch', 'schnitzel', 'schweinefleisch', 'gulasch', 'fleisch']],
		['Fisch', '🐟', 'fleisch', null, ['lachs', 'fischstäbchen', 'thunfisch', 'forelle', 'seelachs']],
		['Garnelen', '🦐', 'fleisch', null, ['shrimps', 'krabben']],
		['Tofu', '🧆', 'fleisch', null, ['veggie', 'falafel']],
		// Frühstück
		['Marmelade', '🍓', 'fruehstueck', null, ['konfitüre', 'gelee']],
		['Honig', '🍯', 'fruehstueck', null, []],
		['Nutella', '🍫', 'fruehstueck', null, ['nussnougatcreme', 'schokocreme']],
		['Müsli', '🥣', 'fruehstueck', null, ['müesli', 'haferflocken', 'granola']],
		['Cornflakes', '🥣', 'fruehstueck', null, ['flakes', 'cerealien']],
		['Erdnussbutter', '🥜', 'fruehstueck', null, []],
		// Vorrat & Konserven
		['Nudeln', '🍝', 'vorrat', 'g', ['spaghetti', 'penne', 'fusilli', 'pasta', 'lasagneplatten', 'tagliatelle', 'spätzle']],
		['Reis', '🍚', 'vorrat', 'g', ['basmati', 'basmatireis', 'risotto', 'milchreis']],
		['Mehl', '🌾', 'vorrat', 'kg', ['weizenmehl', 'dinkelmehl']],
		['Zucker', '🍬', 'vorrat', 'kg', ['puderzucker', 'rohrzucker']],
		['Öl', '🫒', 'vorrat', 'Flasche', ['olivenöl', 'rapsöl', 'sonnenblumenöl', 'speiseöl']],
		['Essig', '🫙', 'vorrat', 'Flasche', ['balsamico']],
		['Tomaten (Dose)', '🥫', 'vorrat', 'Dose', ['dosentomaten', 'passierte tomaten', 'passata', 'tomatenmark', 'stückige tomaten']],
		['Kidneybohnen', '🥫', 'vorrat', 'Dose', ['bohnen', 'kichererbsen', 'linsen']],
		['Mais (Dose)', '🥫', 'vorrat', 'Dose', []],
		['Brühe', '🍲', 'vorrat', null, ['gemüsebrühe', 'hühnerbrühe', 'brühwürfel', 'fond']],
		['Ketchup', '🍅', 'vorrat', 'Flasche', []],
		['Mayonnaise', '🥚', 'vorrat', null, ['mayo', 'remoulade']],
		['Senf', '🌭', 'vorrat', null, []],
		['Pesto', '🌿', 'vorrat', 'Glas', []],
		['Sojasoße', '🥢', 'vorrat', 'Flasche', ['sojasauce']],
		['Nüsse', '🥜', 'vorrat', 'g', ['walnüsse', 'mandeln', 'haselnüsse', 'cashews', 'erdnüsse']],
		['Kaffee', '☕', 'vorrat', null, ['kaffeebohnen', 'kaffeepads', 'kaffeekapseln']],
		['Tee', '🍵', 'vorrat', 'Pck.', ['früchtetee', 'pfefferminztee', 'grüner tee']],
		['Kakao', '🍫', 'vorrat', null, ['kakaopulver', 'kaba']],
		['Couscous', '🍚', 'vorrat', null, ['bulgur', 'quinoa']],
		// Gewürze & Backen
		['Salz', '🧂', 'gewuerze', null, ['meersalz']],
		['Pfeffer', '🧂', 'gewuerze', null, []],
		['Gewürze', '🧂', 'gewuerze', null, ['paprikapulver', 'curry', 'oregano', 'zimt', 'muskat', 'chili']],
		['Backpulver', '🧁', 'gewuerze', 'Pck.', ['natron']],
		['Hefe', '🧁', 'gewuerze', null, ['trockenhefe']],
		['Vanillezucker', '🧁', 'gewuerze', 'Pck.', ['vanille']],
		['Speisestärke', '🌾', 'gewuerze', null, ['stärke', 'mondamin']],
		['Schokostreusel', '🧁', 'gewuerze', null, ['streusel', 'kuvertüre']],
		// Tiefkühl
		['Pizza', '🍕', 'tk', null, ['tiefkühlpizza']],
		['Pommes', '🍟', 'tk', null, ['pommes frites', 'kroketten']],
		['Eis', '🍦', 'tk', null, ['speiseeis', 'eiscreme']],
		['TK-Gemüse', '🥶', 'tk', null, ['erbsen', 'rahmspinat', 'tiefkühlgemüse', 'buttergemüse']],
		['Fischstäbchen', '🐟', 'tk', 'Pck.', []],
		['Beeren (TK)', '🫐', 'tk', null, ['tiefkühlbeeren']],
		// Süßes & Snacks
		['Schokolade', '🍫', 'suess', null, ['schoki', 'schokoriegel']],
		['Chips', '🥔', 'suess', 'Tüte', ['kartoffelchips']],
		['Kekse', '🍪', 'suess', null, ['plätzchen', 'cookies', 'butterkekse']],
		['Gummibärchen', '🧸', 'suess', 'Tüte', ['gummibären', 'fruchtgummi']],
		['Salzstangen', '🥨', 'suess', null, ['brezeln (snack)', 'cracker']],
		['Popcorn', '🍿', 'suess', null, []],
		['Bonbons', '🍬', 'suess', null, []],
		// Getränke
		['Wasser', '💧', 'getraenke', 'Kiste', ['mineralwasser', 'sprudel', 'stilles wasser']],
		['Saft', '🧃', 'getraenke', 'l', ['apfelsaft', 'orangensaft', 'multivitaminsaft']],
		['Schorle', '🧃', 'getraenke', null, ['apfelschorle']],
		['Limo', '🥤', 'getraenke', null, ['limonade', 'cola', 'fanta', 'sprite', 'eistee']],
		['Bier', '🍺', 'getraenke', null, ['pils', 'radler']],
		['Wein', '🍷', 'getraenke', 'Flasche', ['rotwein', 'weißwein', 'rosé', 'sekt']],
		['Sirup', '🧃', 'getraenke', 'Flasche', []],
		// Haushalt
		['Toilettenpapier', '🧻', 'haushalt', 'Pck.', ['klopapier']],
		['Küchenrolle', '🧻', 'haushalt', null, ['küchenpapier', 'zewa']],
		['Spülmittel', '🧽', 'haushalt', 'Flasche', ['spüli']],
		['Spülmaschinentabs', '🍽️', 'haushalt', 'Pck.', ['tabs', 'geschirrspültabs']],
		['Waschmittel', '🧺', 'haushalt', null, ['weichspüler']],
		['Müllbeutel', '🗑️', 'haushalt', 'Rolle', ['müllsäcke', 'mülltüten']],
		['Schwämme', '🧽', 'haushalt', null, ['schwamm', 'spültücher']],
		['Alufolie', '🥡', 'haushalt', 'Rolle', ['frischhaltefolie', 'backpapier', 'gefrierbeutel']],
		['Batterien', '🔋', 'haushalt', null, []],
		['Kerzen', '🕯️', 'haushalt', null, ['teelichter']],
		['Putzmittel', '🧴', 'haushalt', null, ['allzweckreiniger', 'glasreiniger', 'wc-reiniger', 'entkalker']],
		// Drogerie
		['Zahnpasta', '🪥', 'drogerie', null, ['zahncreme', 'zahnbürste']],
		['Duschgel', '🧴', 'drogerie', null, ['seife', 'flüssigseife']],
		['Shampoo', '🧴', 'drogerie', null, ['spülung']],
		['Deo', '🧴', 'drogerie', null, ['deodorant']],
		['Taschentücher', '🤧', 'drogerie', 'Pck.', ['tempos']],
		['Windeln', '👶', 'drogerie', 'Pck.', ['feuchttücher']],
		['Creme', '🧴', 'drogerie', null, ['sonnencreme', 'handcreme']],
		['Pflaster', '🩹', 'drogerie', null, []],
		['Wattepads', '☁️', 'drogerie', null, ['wattestäbchen']],
	];

	/** Häufige Endungen deutscher Komposita, wenn kein Katalogeintrag passt */
	private const SUFFIXES = [
		'saft' => ['🧃', 'getraenke'], 'drink' => ['🥛', 'milch'], 'wasser' => ['💧', 'getraenke'], 'tee' => ['🍵', 'vorrat'],
		'brot' => ['🍞', 'brot'], 'brötchen' => ['🥖', 'brot'], 'kuchen' => ['🍰', 'brot'],
		'käse' => ['🧀', 'milch'], 'milch' => ['🥛', 'milch'], 'joghurt' => ['🥣', 'milch'], 'sahne' => ['🥛', 'milch'],
		'wurst' => ['🌭', 'fleisch'], 'fleisch' => ['🥩', 'fleisch'], 'fisch' => ['🐟', 'fleisch'], 'schnitzel' => ['🥩', 'fleisch'],
		'nudeln' => ['🍝', 'vorrat'], 'soße' => ['🥫', 'vorrat'], 'sauce' => ['🥫', 'vorrat'], 'öl' => ['🫒', 'vorrat'],
		'mehl' => ['🌾', 'vorrat'], 'zucker' => ['🍬', 'vorrat'], 'bohnen' => ['🥫', 'vorrat'],
		'salat' => ['🥬', 'obst'], 'kohl' => ['🥬', 'obst'], 'beeren' => ['🫐', 'obst'], 'äpfel' => ['🍎', 'obst'],
		'schokolade' => ['🍫', 'suess'], 'kekse' => ['🍪', 'suess'], 'eis' => ['🍦', 'tk'],
		'reiniger' => ['🧴', 'haushalt'], 'papier' => ['🧻', 'haushalt'], 'folie' => ['🥡', 'haushalt'],
		'creme' => ['🧴', 'drogerie'], 'gel' => ['🧴', 'drogerie'],
	];

	private static ?array $index = null;
	private static array $classified = [];
	/** @var array<string, array<string, int>> Sprache => (name/alias (klein) => Index in ITEMS) */
	private static array $foreign = [];

	/** Katalogsprache zu einem Nextcloud-Sprachcode („it“, „en_GB“, …); ohne Übersetzung Deutsch */
	public static function language(string $code): string {
		$lang = strtolower(substr($code, 0, 2));
		return isset(CatalogTranslations::ITEMS[$lang]) ? $lang : 'de';
	}

	/** Alle Katalogeinträge in einer Sprache (für Apps zum Zwischenspeichern) */
	public static function all(string $lang = 'de'): array {
		$out = [];
		foreach (self::ITEMS as $rank => [$name, $icon, $cat, $unit, $aliases]) {
			[$name, $aliases] = CatalogTranslations::ITEMS[$lang][$name] ?? [$name, $aliases];
			$out[] = ['name' => $name, 'icon' => $icon, 'category' => $cat, 'unit' => $unit, 'aliases' => $aliases, 'rank' => $rank];
		}
		return $out;
	}

	public static function categories(): array {
		$out = [];
		$order = 0;
		foreach (self::CATEGORIES as $id => [$name, $icon]) {
			$out[] = ['id' => $id, 'name' => $name, 'icon' => $icon, 'order' => $order++];
		}
		return $out;
	}

	public static function categoryOrder(string $id): int {
		$i = array_search($id, array_keys(self::CATEGORIES), true);
		return $i === false ? 99 : $i;
	}

	public static function key(string $name): string {
		return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
	}

	/** Exakter Katalogeintrag (Name oder Suchwort, Deutsch zuerst); Name und Suchwörter in der Sprache $lang */
	public static function find(string $name, string $lang = 'de'): ?array {
		$k = str_replace('’', "'", self::key($name));
		$i = self::index()[$k] ?? null;
		foreach (array_keys(CatalogTranslations::ITEMS) as $l) {
			$i ??= self::foreignIndex($l)[$k] ?? null;
		}
		if ($i === null) {
			return null;
		}
		$item = self::ITEMS[$i];
		[$item[0], $item[4]] = CatalogTranslations::ITEMS[$lang][$item[0]] ?? [$item[0], $item[4]];
		return $item;
	}

	/**
	 * Italienische und englische Wortgruppen: Im Italienischen steht das Hauptwort vorn
	 * („succo di mela“), im Englischen hinten („apple juice“).
	 *
	 * @param bool $sharedWords auch Wörter beachten, die es im deutschen Katalog gibt („Pizza“)
	 */
	private static function findPhrase(string $k, bool $sharedWords): ?array {
		$words = preg_split('/\s+/u', str_replace(['’', "'"], ["'", "' "], $k)) ?: [];
		$count = count($words);
		if ($count < 2) {
			return null;
		}
		foreach ([['it', true], ['en', false], ['it', false], ['en', true]] as [$lang, $fromStart]) {
			$idx = self::foreignIndex($lang);
			for ($len = $count - 1; $len > 0; $len--) {
				$part = array_slice($words, $fromStart ? 0 : $count - $len, $len);
				$phrase = str_replace("' ", "'", implode(' ', $part));
				if (isset($idx[$phrase]) && ($sharedWords || !isset(self::index()[$phrase]))) {
					return self::ITEMS[$idx[$phrase]];
				}
			}
		}
		return null;
	}

	/**
	 * Symbol und Kategorie für einen beliebigen Artikelnamen.
	 * @return array{icon: string, category: string}
	 */
	public static function classify(string $name): array {
		$k = self::key($name);
		if (isset(self::$classified[$k])) {
			return self::$classified[$k];
		}
		$result = null;
		$item = self::find($k);
		if ($item === null) {
			// „Tomaten (passiert)“, „Milch 3,5 %“ → erstes Wort bzw. ohne Klammer probieren
			$base = trim(preg_replace('/\s*\(.*\)\s*|\s+\d.*$/u', '', $k) ?? $k);
			$item = $base !== $k ? self::find($base) : null;
			// Deutsche Wortgruppen („Gnocchi mit Salbeibutter“) laufen weiter über die Endung
			if (!preg_match('/\s(?:mit|und|oder|ohne|zum|zur|nach|für|aus|vom)\s/u', $base)) {
				$item ??= self::findPhrase($base, false);
			}
		}
		if ($item !== null) {
			$result = ['icon' => $item[1], 'category' => $item[2]];
		} else {
			// Längstes bekanntes Wort am Ende (Komposita: „Vollkornbrot“, „Apfelsaft“)
			$best = null;
			$bestLen = 0;
			foreach (self::index() as $word => $i) {
				$len = mb_strlen($word);
				if ($len >= 3 && $len > $bestLen && $len < mb_strlen($k) && str_ends_with($k, $word)) {
					$best = self::ITEMS[$i];
					$bestLen = $len;
				}
			}
			foreach (self::SUFFIXES as $suffix => [$icon, $cat]) {
				$len = mb_strlen($suffix);
				if ($len > $bestLen && str_ends_with($k, $suffix)) {
					$best = [null, $icon, $cat];
					$bestLen = $len;
				}
			}
			$best ??= self::findPhrase($base, true);
			$result = $best !== null ? ['icon' => $best[1], 'category' => $best[2]] : ['icon' => self::CATEGORIES['sonstiges'][1], 'category' => 'sonstiges'];
		}
		return self::$classified[$k] = $result;
	}

	/**
	 * Wie gut passt ein Name zur Suche? 0 = gar nicht, 4 = exakt,
	 * 3 = Anfang, 2 = Wortanfang/Suchwort, 1 = irgendwo enthalten.
	 */
	public static function matchScore(string $name, string $query, array $aliases = []): int {
		$q = self::key($query);
		if ($q === '') {
			return 1;
		}
		$n = self::key($name);
		if ($n === $q) {
			return 4;
		}
		if (str_starts_with($n, $q)) {
			return 3;
		}
		foreach (preg_split('/[\s\-\/(]+/u', $n) ?: [] as $word) {
			if ($word !== '' && str_starts_with($word, $q)) {
				return 2;
			}
		}
		foreach ($aliases as $a) {
			if (str_starts_with(self::key($a), $q)) {
				return 2;
			}
		}
		if (mb_strlen($q) >= 3 && str_contains($n, $q)) {
			return 1;
		}
		return 0;
	}

	/** @return array<string, int> */
	private static function foreignIndex(string $lang): array {
		if (!isset(self::$foreign[$lang])) {
			$idx = [];
			foreach (self::ITEMS as $i => [$german]) {
				[$name, $aliases] = CatalogTranslations::ITEMS[$lang][$german] ?? [null, []];
				foreach ($name === null ? [] : [$name, ...$aliases] as $word) {
					$idx[self::key($word)] ??= $i;
				}
			}
			self::$foreign[$lang] = $idx;
		}
		return self::$foreign[$lang];
	}

	/** name/alias (klein) => Index in ITEMS */
	private static function index(): array {
		if (self::$index === null) {
			self::$index = [];
			foreach (self::ITEMS as $i => [$name, , , , $aliases]) {
				self::$index[self::key($name)] ??= $i;
				foreach ($aliases as $a) {
					self::$index[self::key($a)] ??= $i;
				}
			}
		}
		return self::$index;
	}
}
