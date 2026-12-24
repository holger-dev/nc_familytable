<?php

declare(strict_types=1);

namespace OCA\Familytable\Tests\Unit;

use OCA\Familytable\Service\Catalog;
use OCA\Familytable\Service\CatalogTranslations;
use OCA\Familytable\Service\IngredientParser;
use OCA\Familytable\Service\Units;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Katalog, Einheiten und Zutaten auf Italienisch und Englisch */
class TranslationTest extends TestCase {

	public static function languages(): array {
		return [['it'], ['en']];
	}

	public function testLanguage(): void {
		$this->assertSame('it', Catalog::language('it'));
		$this->assertSame('en', Catalog::language('en_GB'));
		$this->assertSame('de', Catalog::language('de_DE'));
		$this->assertSame('de', Catalog::language('fr'));
	}

	#[DataProvider('languages')]
	public function testCatalogIsComplete(string $lang): void {
		$german = Catalog::all();
		$this->assertSame([], array_diff(array_column($german, 'name'), array_keys(CatalogTranslations::ITEMS[$lang])));
		$this->assertSame([], array_diff(array_keys(CatalogTranslations::ITEMS[$lang]), array_column($german, 'name')));
		$keys = array_map(fn ($i) => Catalog::key($i['name']), Catalog::all($lang));
		$this->assertSame(count($keys), count(array_unique($keys)));
	}

	#[DataProvider('languages')]
	public function testEveryWordKeepsItsCategory(string $lang): void {
		$wrong = [];
		foreach (Catalog::all($lang) as $item) {
			foreach ([$item['name'], ...$item['aliases']] as $word) {
				$c = Catalog::classify($word)['category'];
				if ($c !== $item['category']) {
					$wrong[] = "$word: $c statt {$item['category']}";
				}
			}
		}
		$this->assertSame([], $wrong);
	}

	public static function phrases(): array {
		return [
			['latte fresco', 'milch'], ['succo di ananas', 'getraenke'], ['olio di mais', 'vorrat'], ['yogurt alla fragola', 'milch'],
			['petto di pollo a fette', 'fleisch'], ['penne rigate', 'vorrat'], ['olio extravergine d’oliva', 'vorrat'],
			['pineapple juice', 'getraenke'], ['organic whole milk', 'milch'], ['strawberry jam', 'fruehstueck'], ['frozen pizza', 'tk'],
			// Deutsch bleibt, wie es war
			['Pizza Käse', 'milch'], ['Chips Paprika', 'obst'], ['Gnocchi mit Salbeibutter', 'milch'], ['Panna Cotta mit Himbeersoße', 'vorrat'], ['Grillkohle', 'sonstiges'],
		];
	}

	#[DataProvider('phrases')]
	public function testPhrases(string $name, string $category): void {
		$this->assertSame($category, Catalog::classify($name)['category']);
	}

	/** Was die Oberfläche als Einheit anzeigt, muss beim Speichern wieder dieselbe Einheit ergeben */
	#[DataProvider('languages')]
	public function testUnitLabelsRoundTrip(string $lang): void {
		$data = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/' . $lang . '.json'), true);
		$count = 0;
		foreach ($data['translations'] as $key => $labels) {
			if (preg_match('/^_([^ ]+)_::_\1_$/u', $key, $m) && !str_contains($m[1], '%')) {
				foreach ($labels as $label) {
					$this->assertSame($m[1], Units::canonical($label), "$lang: $label");
				}
				$count++;
			}
		}
		$this->assertGreaterThan(20, $count);
	}

	public function testGermanUnitsStay(): void {
		foreach (['Stück', 'stk', 'Pck.', 'Dosen', 'g', 'Karton', 'Tasse'] as $u) {
			$this->assertSame($u, Units::canonical($u));
		}
	}

	public static function lines(): array {
		return [
			['2 confezioni di latte', 'latte', 2.0, 'Pck.', null],
			['200 g di farina', 'farina', 200.0, 'g', null],
			["1 cucchiaio d'olio", 'olio', 1.0, 'EL', null],
			['2 cucchiaini zucchero', 'zucchero', 2.0, 'TL', null],
			["2 spicchi d’aglio, tritati", 'aglio', 2.0, 'Zehe', 'tritati'],
			['2 etti di prosciutto', 'prosciutto', 200.0, 'g', null],
			['2 chili di patate', 'patate', 2.0, 'kg', null],
			['2 Chili gehackt', 'Chili gehackt', 2.0, null, null],
			['3 uova', 'uova', 3.0, null, null],
			['sale q.b.', 'sale', null, null, 'q.b.'],
			['2 cups of milk', 'milk', 2.0, 'Tasse', null],
			['1 can chopped tomatoes', 'chopped tomatoes', 1.0, 'Dose', null],
			['2 to 3 cloves garlic, crushed', 'garlic', 3.0, 'Zehe', 'crushed'],
			['1 tablespoon olive oil', 'olive oil', 1.0, 'EL', null],
		];
	}

	#[DataProvider('lines')]
	public function testParse(string $line, string $name, ?float $qty, ?string $unit, ?string $note): void {
		$p = IngredientParser::parse($line);
		$this->assertSame([$name, $qty, $unit, $note], [$p['name'], $p['quantity'], $p['unit'], $p['note']]);
	}
}
