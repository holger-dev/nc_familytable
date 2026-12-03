<?php

declare(strict_types=1);

namespace OCA\Familytable\Tests\Unit;

use OCA\Familytable\Service\Catalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CatalogTest extends TestCase {

	public static function names(): array {
		return [
			['Milch', '🥛', 'milch'],
			['vollmilch', '🥛', 'milch'],
			['Apfelsaft', '🧃', 'getraenke'],
			['Spaghetti', '🍝', 'vorrat'],
			['Milchreis', '🍚', 'vorrat'],
			['Vollkornbrot', '🍞', 'brot'],
			['Tomaten (passiert)', '🍅', 'obst'],
			['Milch 3,5 %', '🥛', 'milch'],
			['Klopapier', '🧻', 'haushalt'],
			['Grillkohle', '🛒', 'sonstiges'],
		];
	}

	#[DataProvider('names')]
	public function testClassify(string $name, string $icon, string $category): void {
		$this->assertSame(['icon' => $icon, 'category' => $category], Catalog::classify($name));
	}

	public function testEveryItemHasKnownCategory(): void {
		$cats = array_column(Catalog::categories(), 'id');
		foreach (Catalog::all() as $item) {
			$this->assertContains($item['category'], $cats, $item['name']);
			$this->assertNotSame('', $item['icon'], $item['name']);
		}
	}

	public function testNoDuplicateNames(): void {
		$keys = array_map(fn ($i) => Catalog::key($i['name']), Catalog::all());
		$this->assertSame(count($keys), count(array_unique($keys)));
	}

	public function testMatchScore(): void {
		$this->assertSame(4, Catalog::matchScore('Milch', 'milch'));
		$this->assertSame(3, Catalog::matchScore('Milchreis', 'mil'));
		$this->assertSame(2, Catalog::matchScore('Tomaten (Dose)', 'dos'));
		$this->assertSame(2, Catalog::matchScore('Nudeln', 'spag', ['spaghetti']));
		$this->assertSame(1, Catalog::matchScore('Hafermilch', 'milch'));
		$this->assertSame(0, Catalog::matchScore('Brot', 'xyz'));
		$this->assertSame(0, Catalog::matchScore('Hafermilch', 'il'));
	}
}
