<?php

declare(strict_types=1);

namespace OCA\Familytable\Tests\Unit;

use OCA\Familytable\Service\ShoppingService;
use PHPUnit\Framework\TestCase;

class CombineTest extends TestCase {

	public function testSameUnit(): void {
		$this->assertSame([1.5, 'l', null], ShoppingService::combine(1.0, 'l', null, 0.5, 'l', null));
		$this->assertSame([3.0, 'Stück', 1.0], ShoppingService::combine(2.0, 'Stück', 1.0, 1.0, 'stück', null));
	}

	public function testConvertsUnits(): void {
		// 150 ml (75 da) + 2 l (1,5 da) = 2,15 l (1,575 da)
		$this->assertSame([2.15, 'l', 1.575], ShoppingService::combine(150.0, 'ml', 75.0, 2.0, 'l', 1.5));
		$this->assertSame([800.0, 'g', null], ShoppingService::combine(300.0, 'g', null, 0.5, 'kg', null));
		$this->assertSame([1.25, 'kg', null], ShoppingService::combine(750.0, 'g', null, 0.5, 'kg', null));
		$this->assertSame([4.0, null, null], ShoppingService::combine(2.0, null, null, 2.0, null, null));
	}

	public function testMissingQuantityAndIncompatible(): void {
		$this->assertSame([2.0, 'l', null], ShoppingService::combine(null, null, null, 2.0, 'l', null));
		$this->assertSame([2.0, 'l', 0.5], ShoppingService::combine(2.0, 'l', 0.5, null, null, null));
		$this->assertNull(ShoppingService::combine(2.0, 'l', null, 3.0, 'Stück', null));
		$this->assertNull(ShoppingService::combine(1.0, 'Dose', null, 400.0, 'g', null));
	}
}
