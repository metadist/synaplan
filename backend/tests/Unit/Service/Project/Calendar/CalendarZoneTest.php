<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Calendar;

use App\Service\Project\Calendar\CalendarZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Recur\RRuleIterator;

/**
 * The description of a zone in a calendar file says the same time as the
 * zone itself: whoever reads the file without knowing the zone's name gets
 * the hour right.
 */
final class CalendarZoneTest extends TestCase
{
    private const NOW = '2026-12-28 12:00';

    #[DataProvider('zones')]
    public function testTheDescriptionSaysTheTimeOfTheZone(string $name, string $from): void
    {
        $zone = new \DateTimeZone($name);
        $start = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
        $observances = self::observances(self::describe($zone, $start), $start->modify('+16 years'));

        for ($at = $start; $at < $start->modify('+15 years'); $at = $at->modify('+61 hours')) {
            self::assertSame($zone->getOffset($at), self::offsetAt($observances, $at->getTimestamp()), $name.' at '.$at->format('c'));
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function zones(): iterable
    {
        foreach (['Europe/Berlin', 'America/New_York', 'Australia/Lord_Howe', 'America/Santiago', 'Africa/Cairo', 'Africa/Casablanca', 'Europe/Istanbul', 'Asia/Kolkata', 'Asia/Calcutta', 'Europe/Kiev', 'Asia/Jerusalem'] as $zone) {
            yield $zone => [$zone, '2027-02-01 09:00'];
        }
        yield 'a series that began when Istanbul still changed its clocks' => ['Europe/Istanbul', '2014-02-01 09:00'];
        yield 'a series that began years ago' => ['Europe/Berlin', '2019-06-01 09:00'];
        yield 'a series far ahead' => ['America/New_York', '2031-07-01 09:00'];
    }

    public function testAClockWithAYearlyRuleIsWrittenAsThatRule(): void
    {
        $berlin = self::describe(new \DateTimeZone('Europe/Berlin'), new \DateTimeImmutable('2027-02-01 09:00', new \DateTimeZone('UTC')));

        self::assertCount(1, $berlin->select('DAYLIGHT'));
        self::assertCount(1, $berlin->select('STANDARD'));
        self::assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU', $berlin->serialize());
        self::assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', $berlin->serialize());

        $newYork = self::describe(new \DateTimeZone('America/New_York'), new \DateTimeImmutable('2027-02-01 09:00', new \DateTimeZone('UTC')));
        self::assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=2SU', $newYork->serialize());
        self::assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=11;BYDAY=1SU', $newYork->serialize());
    }

    public function testAZoneThatIsOnlyAnOffsetKeepsThatOffset(): void
    {
        $zone = self::describe(new \DateTimeZone('+05:30'), new \DateTimeImmutable('2027-02-01 09:00', new \DateTimeZone('UTC')));

        self::assertCount(0, $zone->select('DAYLIGHT'));
        self::assertCount(1, $zone->select('STANDARD'));
        self::assertSame('+0530', (string) $zone->select('STANDARD')[0]->TZOFFSETFROM);
        self::assertSame('+0530', (string) $zone->select('STANDARD')[0]->TZOFFSETTO);
    }

    private static function describe(\DateTimeZone $zone, \DateTimeImmutable $from): Component
    {
        $calendar = new VCalendar();
        CalendarZone::describe($calendar, $zone, $from, new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')));

        return $calendar->select('VTIMEZONE')[0];
    }

    /**
     * @return list<array{0: int, 1: int}> when an offset begins, and the offset
     */
    private static function observances(Component $zone, \DateTimeImmutable $until): array
    {
        $begins = [];
        foreach ([...$zone->select('STANDARD'), ...$zone->select('DAYLIGHT')] as $observance) {
            $before = self::seconds((string) $observance->TZOFFSETFROM);
            $after = self::seconds((string) $observance->TZOFFSETTO);
            $first = new \DateTimeImmutable((string) $observance->DTSTART, new \DateTimeZone('UTC'));
            $starts = [$first];
            if (isset($observance->RRULE)) {
                $starts = [];
                foreach (new RRuleIterator((string) $observance->RRULE, $first) as $start) {
                    if (null === $start || $start > $until) {
                        break;
                    }
                    $starts[] = $start;
                }
            }
            foreach ($starts as $start) {
                $begins[] = [$start->getTimestamp() - $before, $after];
            }
        }
        sort($begins);

        return $begins;
    }

    /**
     * @param list<array{0: int, 1: int}> $observances
     */
    private static function offsetAt(array $observances, int $at): ?int
    {
        $offset = null;
        foreach ($observances as [$begin, $after]) {
            if ($begin > $at) {
                break;
            }
            $offset = $after;
        }

        return $offset;
    }

    private static function seconds(string $offset): int
    {
        self::assertSame(1, preg_match('/^([+-])(\d{2})(\d{2})(\d{2})?$/', $offset, $part));

        return ('-' === $part[1] ? -1 : 1) * ((int) $part[2] * 3600 + (int) $part[3] * 60 + (int) ($part[4] ?? 0));
    }
}
