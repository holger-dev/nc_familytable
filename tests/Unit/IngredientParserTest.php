<?php

declare(strict_types=1);

namespace OCA\Familytable\Tests\Unit;

use OCA\Familytable\Service\IngredientParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IngredientParserTest extends TestCase {

	public static function lines(): array {
		return [
			['1 l Milch', 'Milch', 1.0, 'l', null],
			['200g Mehl', 'Mehl', 200.0, 'g', null],
			['1/2 TL Salz', 'Salz', 0.5, 'TL', null],
			['1 1/2 Tassen Reis', 'Reis', 1.5, 'Tasse', null],
			['1 ½ EL Öl', 'Öl', 1.5, 'EL', null],
			['½ Bund Petersilie', 'Petersilie', 0.5, 'Bund', null],
			['1,5 kg Kartoffeln', 'Kartoffeln', 1.5, 'kg', null],
			['1.000 g Mehl', 'Mehl', 1000.0, 'g', null],
			['1.500,5 g Mehl', 'Mehl', 1500.5, 'g', null],
			['1.250 kg Kartoffeln', 'Kartoffeln', 1.25, 'kg', null],
			['1-1.500 kg Hack', 'Hack', 1.5, 'kg', null],
			['0.750-1.250 kg Hack', 'Hack', 1.25, 'kg', null],
			['1.250-2 kg Hack', 'Hack', 2.0, 'kg', null],
			['1.000-1.500 g Mehl', 'Mehl', 1500.0, 'g', null],
			['0.125 l Milch', 'Milch', 0.125, 'l', null],
			['1.5 kg Kartoffeln', 'Kartoffeln', 1.5, 'kg', null],
			['1000 g Mehl', 'Mehl', 1000.0, 'g', null],
			['2-3 Zwiebeln, gehackt', 'Zwiebeln', 3.0, null, 'gehackt'],
			['1 Dose Tomaten (400 g)', 'Tomaten', 1.0, 'Dose', '400 g'],
			['1 Pck. Vanillezucker', 'Vanillezucker', 1.0, 'Pck.', null],
			['3 Eier', 'Eier', 3.0, null, null],
			['Salz und Pfeffer', 'Salz und Pfeffer', null, null, null],
			['2 Blätter', 'Blätter', 2.0, null, null],
			['1 Prise', 'Prise', 1.0, null, null],
		];
	}

	#[DataProvider('lines')]
	public function testParse(string $line, string $name, ?float $qty, ?string $unit, ?string $note): void {
		$p = IngredientParser::parse($line);
		$this->assertSame($name, $p['name']);
		if ($qty === null) {
			$this->assertNull($p['quantity']);
		} else {
			$this->assertEqualsWithDelta($qty, $p['quantity'], 0.0001);
		}
		$this->assertSame($unit, $p['unit']);
		$this->assertSame($note, $p['note']);
	}

	public function testToNumber(): void {
		$this->assertSame(0.5, IngredientParser::toNumber('0,5'));
		$this->assertSame(0.5, IngredientParser::toNumber('1/2'));
		$this->assertSame(0.75, IngredientParser::toNumber('¾'));
		$this->assertSame(1000.0, IngredientParser::toNumber('1.000'));
		$this->assertSame(1000.0, IngredientParser::toNumber('1.000', 'g'));
		$this->assertSame(1.25, IngredientParser::toNumber('1.250', 'kg'));
		$this->assertSame(1.25, IngredientParser::toNumber('1.250', 'Liter'));
		$this->assertSame(1250.5, IngredientParser::toNumber('1.250,5', 'kg'));
		$this->assertSame(0.125, IngredientParser::toNumber('0.125'));
		$this->assertNull(IngredientParser::toNumber('viel'));
		$this->assertNull(IngredientParser::toNumber('1/0'));
	}

	public function testFormatNumber(): void {
		$this->assertSame('0,5', IngredientParser::formatNumber(0.5));
		$this->assertSame('1', IngredientParser::formatNumber(1.0));
		$this->assertSame('1,25', IngredientParser::formatNumber(1.25));
		$this->assertSame('1000', IngredientParser::formatNumber(1000.0));
	}
}
