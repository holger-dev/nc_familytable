<?php

declare(strict_types=1);

namespace OCA\Familytable\Service;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Kalenderwochen und Stichtage. Reine Hilfsklasse ohne Nextcloud-Abhängigkeiten.
 */
class WeekHelper {

	/** Normalisiert „2026-W49“ bzw. „2026-W9“; null/'' => aktuelle Woche */
	public static function parseWeek(?string $week, DateTimeZone $tz, ?DateTimeImmutable $now = null): array {
		if ($week === null || $week === '') {
			$now = ($now ?? new DateTimeImmutable('now'))->setTimezone($tz);
			return [(int)$now->format('o'), (int)$now->format('W')];
		}
		if (!preg_match('/^(\d{4})-?W(\d{1,2})$/i', trim($week), $m)) {
			throw new InvalidArgumentException('Ungültige Kalenderwoche, erwartet z. B. 2026-W49');
		}
		$year = (int)$m[1];
		$w = (int)$m[2];
		$weeksInYear = (int)(new DateTimeImmutable('@0'))->setISODate($year, 53, 1)->format('W') === 53 ? 53 : 52;
		if ($w < 1 || $w > $weeksInYear) {
			throw new InvalidArgumentException('Ungültige Kalenderwoche');
		}
		return [$year, $w];
	}

	public static function format(int $year, int $week): string {
		return sprintf('%04d-W%02d', $year, $week);
	}

	public static function monday(int $year, int $week, DateTimeZone $tz): DateTimeImmutable {
		return (new DateTimeImmutable('now', $tz))->setISODate($year, $week, 1)->setTime(0, 0);
	}

	/** Woche, in der ein Datum (Y-m-d) liegt */
	public static function weekOfDay(string $day, DateTimeZone $tz): array {
		$d = self::parseDay($day, $tz);
		return [(int)$d->format('o'), (int)$d->format('W')];
	}

	public static function parseDay(string $day, DateTimeZone $tz): DateTimeImmutable {
		$d = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $tz);
		if ($d === false || $d->format('Y-m-d') !== $day) {
			throw new InvalidArgumentException('Ungültiges Datum, erwartet JJJJ-MM-TT');
		}
		return $d;
	}

	/**
	 * Stichtag für eine Woche: Wochentag (1=Mo … 7=So) und Uhrzeit in der Vorwoche.
	 */
	public static function voteDeadline(int $year, int $week, int $weekday, string $time, DateTimeZone $tz): DateTimeImmutable {
		[$h, $min] = self::parseTime($time);
		$weekday = max(1, min(7, $weekday));
		return self::monday($year, $week, $tz)
			->modify('-7 days')
			->modify('+' . ($weekday - 1) . ' days')
			->setTime($h, $min);
	}

	/** @return array{0:int,1:int} */
	public static function parseTime(string $time): array {
		if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m)) {
			throw new InvalidArgumentException('Ungültige Uhrzeit, erwartet HH:MM');
		}
		return [(int)$m[1], (int)$m[2]];
	}

	/** Nächster Zeitpunkt „Wochentag HH:MM“ nach $now (1 = Montag … 7 = Sonntag) */
	public static function nextOccurrence(int $weekday, int $hour, int $minute, DateTimeImmutable $now, DateTimeZone $tz): DateTimeImmutable {
		$local = $now->setTimezone($tz);
		$days = ($weekday - (int)$local->format('N') + 7) % 7;
		$candidate = $local->setTime($hour, $minute)->modify('+' . $days . ' days');
		if ($candidate <= $local) {
			$candidate = $candidate->modify('+7 days');
		}
		return $candidate;
	}

	public static function shift(int $year, int $week, int $delta, DateTimeZone $tz): array {
		$d = self::monday($year, $week, $tz)->modify(($delta >= 0 ? '+' : '') . ($delta * 7) . ' days');
		return [(int)$d->format('o'), (int)$d->format('W')];
	}
}
