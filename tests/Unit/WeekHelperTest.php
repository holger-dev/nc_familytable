<?php

declare(strict_types=1);

namespace OCA\Familytable\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Familytable\Service\WeekHelper;
use PHPUnit\Framework\TestCase;

class WeekHelperTest extends TestCase {
	private DateTimeZone $tz;

	protected function setUp(): void {
		$this->tz = new DateTimeZone('Europe/Berlin');
	}

	public function testDefaultDeadlineIsFridayEveningOfPreviousWeek(): void {
		$d = WeekHelper::voteDeadline(2026, 50, 5, '18:00', $this->tz);
		$this->assertSame('2026-12-04T18:00:00+01:00', $d->format(DATE_ATOM));
	}

	public function testDeadlineAcrossYearBoundary(): void {
		// KW 1/2027 beginnt am 04.01.2027, Vorwoche = KW 53/2026
		$d = WeekHelper::voteDeadline(2027, 1, 7, '20:30', $this->tz);
		$this->assertSame('2027-01-03T20:30:00+01:00', $d->format(DATE_ATOM));
	}

	public function testDeadlineRespectsSummerTime(): void {
		$d = WeekHelper::voteDeadline(2026, 27, 5, '18:00', $this->tz);
		$this->assertSame('2026-06-26T18:00:00+02:00', $d->format(DATE_ATOM));
	}

	public function testParseWeek(): void {
		$this->assertSame([2026, 9], WeekHelper::parseWeek('2026-W09', $this->tz));
		$this->assertSame([2026, 53], WeekHelper::parseWeek('2026-W53', $this->tz));
		$now = new DateTimeImmutable('2026-12-03T07:00:00Z');
		$this->assertSame([2026, 49], WeekHelper::parseWeek(null, $this->tz, $now));
	}

	public function testInvalidWeek(): void {
		$this->expectException(InvalidArgumentException::class);
		WeekHelper::parseWeek('2025-W53', $this->tz); // 2025 hat nur 52 Wochen
	}

	public function testShiftAndFormat(): void {
		[$y, $w] = WeekHelper::shift(2026, 53, 1, $this->tz);
		$this->assertSame('2027-W01', WeekHelper::format($y, $w));
		[$y, $w] = WeekHelper::shift(2027, 1, -1, $this->tz);
		$this->assertSame('2026-W53', WeekHelper::format($y, $w));
	}

	public function testWeekOfDayAndInvalidDay(): void {
		$this->assertSame([2026, 50], WeekHelper::weekOfDay('2026-12-13', $this->tz));
		$this->expectException(InvalidArgumentException::class);
		WeekHelper::parseDay('2026-02-30', $this->tz);
	}

	public function testParseTime(): void {
		$this->assertSame([9, 30], WeekHelper::parseTime('9:30'));
		$this->expectException(InvalidArgumentException::class);
		WeekHelper::parseTime('24:00');
	}

	public function testNextOccurrence(): void {
		// Donnerstag, 3.12.2026 12:00 Berlin
		$now = new \DateTimeImmutable('2026-12-03 12:00', $this->tz);
		$this->assertSame('2026-12-05T10:00:00+01:00', WeekHelper::nextOccurrence(6, 10, 0, $now, $this->tz)->format(DATE_ATOM));
		// Heute, aber schon vorbei → nächste Woche
		$this->assertSame('2026-12-10T09:00:00+01:00', WeekHelper::nextOccurrence(4, 9, 0, $now, $this->tz)->format(DATE_ATOM));
		// Heute, noch nicht vorbei
		$this->assertSame('2026-12-03T18:30:00+01:00', WeekHelper::nextOccurrence(4, 18, 30, $now, $this->tz)->format(DATE_ATOM));
	}
}
