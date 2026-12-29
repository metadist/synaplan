<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Calendar;

use App\Entity\ProjectItem;
use App\Service\Project\Calendar\CalendarFileSteps;
use App\Service\Project\Calendar\CalendarZoneClock;
use App\Service\Project\Calendar\ProjectCalendarWriter;
use ICal\Event;
use ICal\ICal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;
use Symfony\Component\Clock\MockClock;

/**
 * What the server writes as a calendar file. Every file is read back by a
 * second parser that shares no code with the one that wrote it.
 */
final class ProjectCalendarWriterTest extends TestCase
{
    private const UUID = '0b8f0e0a-52a5-4b52-9d0c-1f2f3a4b5c6d';

    public function testASingleTimeIsWrittenInUtcWithEverythingTheDateSays(): void
    {
        $date = self::date('Menu tasting', '2027-01-14 17:00', '2027-01-14 18:30');
        $date->setDetail("Bring the list;\nask for the wine, too");
        $date->setPlace('Gasthaus Krone, Hauptstr. 5');
        $date->setContact('Mr Vogt');

        $file = self::write([$date], [], 'Europe/Berlin');

        self::assertStringContainsString("\r\nDTSTART:20270114T170000Z\r\nDTEND:20270114T183000Z\r\n", $file);
        self::assertStringNotContainsString('VTIMEZONE', $file, 'a time in UTC names no zone');
        $event = self::readBack($file)[0];
        self::assertSame(self::UUID, $event->uid);
        self::assertSame('Menu tasting', $event->summary);
        self::assertSame("Bring the list;\nask for the wine, too", str_replace('\n', "\n", (string) $event->description));
        self::assertSame('Gasthaus Krone, Hauptstr. 5', $event->location);
        self::assertSame('CONFIRMED', $event->status);
        self::assertStringContainsString("\r\nSEQUENCE:0\r\n", $file);
    }

    public function testADateWithoutAnEndOrWithAnEndAtItsStartHasNoEnd(): void
    {
        self::assertStringNotContainsString('DTEND', self::write([self::date('Call', '2027-01-14 17:00')]));
        self::assertStringNotContainsString('DTEND', self::write([self::date('Call', '2027-01-14 17:00', '2027-01-14 17:00')]));
    }

    public function testAnAllDayDateEndsTheDayAfterItsLastDay(): void
    {
        $date = self::date('Trade fair', '2027-03-26', '2027-03-28');
        $date->setAllDay(true);

        $file = self::write([$date], [], 'America/New_York');

        self::assertStringContainsString("\r\nDTSTART;VALUE=DATE:20270326\r\nDTEND;VALUE=DATE:20270329\r\n", $file);
        self::assertStringNotContainsString('VTIMEZONE', $file, 'a day has no zone');
    }

    public function testASeriesKeepsItsHourWhenTheClocksChange(): void
    {
        $date = self::date('Yoga', '2027-03-15 17:00', '2027-03-15 18:00');
        $date->setRrule('FREQ=WEEKLY;BYDAY=MO;COUNT=4');

        $file = self::write([$date], [], 'Europe/Berlin');

        self::assertStringContainsString("\r\nDTSTART;TZID=Europe/Berlin:20270315T180000\r\n", $file);
        self::assertStringContainsString('BEGIN:VTIMEZONE', $file);
        $utc = array_map(static fn (Event $event): string => gmdate('Y-m-d H:i', (int) $event->additionalProperties['dtstart_array'][2]), self::readBack($file));
        self::assertSame(['2027-03-15 17:00', '2027-03-22 17:00', '2027-03-29 16:00', '2027-04-05 16:00'], $utc);
    }

    /**
     * A zone keeps the name it came with. Calendar programs know the older
     * name too, and the file describes the zone for one that does not.
     *
     * @param list<string> $utc
     */
    #[DataProvider('olderNames')]
    public function testASeriesInAZoneByItsOlderNameKeepsItsHour(string $zone, string $start, string $local, array $utc): void
    {
        $date = self::date('Yoga', $start);
        $date->setRrule('FREQ=WEEKLY;BYDAY=MO;COUNT=4');

        $file = self::write([$date], [], $zone);

        self::assertStringContainsString("\r\nDTSTART;TZID=".$zone.':'.$local."\r\n", $file);
        self::assertSame(1, preg_match('/^BEGIN:VTIMEZONE\r\nTZID:(.+)\r$/m', $file, $described));
        self::assertSame($zone, $described[1]);
        self::assertSame([], Reader::read($file)->validate());
        self::assertSame($utc, array_map(static fn (Event $event): string => gmdate('Y-m-d H:i', (int) $event->additionalProperties['dtstart_array'][2]), self::readBack($file)));
        // The same with a name no program knows: what is left is the description.
        $clock = CalendarZoneClock::of(Reader::read($file)->select('VTIMEZONE')[0]);
        $steps = new CalendarFileSteps();
        foreach ($utc as $at) {
            $moment = new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
            $wall = new \DateTimeImmutable($moment->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
            self::assertSame($moment->setTimezone(new \DateTimeZone($zone))->format('P'), $clock?->at($wall, $steps)?->getName(), $at);
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: list<string>}>
     */
    public static function olderNames(): iterable
    {
        yield 'India has no summer time' => ['Asia/Calcutta', '2027-03-15 12:30', '20270315T180000', ['2027-03-15 12:30', '2027-03-22 12:30', '2027-03-29 12:30', '2027-04-05 12:30']];
        yield 'into summer time' => ['Europe/Kiev', '2027-03-15 16:00', '20270315T180000', ['2027-03-15 16:00', '2027-03-22 16:00', '2027-03-29 15:00', '2027-04-05 15:00']];
        yield 'out of summer time' => ['Europe/Kiev', '2027-10-18 15:00', '20271018T180000', ['2027-10-18 15:00', '2027-10-25 15:00', '2027-11-01 16:00', '2027-11-08 16:00']];
        yield 'a name that is no place' => ['US/Eastern', '2027-03-08 23:00', '20270308T180000', ['2027-03-08 23:00', '2027-03-15 22:00', '2027-03-22 22:00', '2027-03-29 22:00']];
        yield 'a plain offset, its sign the other way round' => ['Etc/GMT-12', '2027-03-15 06:00', '20270315T180000', ['2027-03-15 06:00', '2027-03-22 06:00', '2027-03-29 06:00', '2027-04-05 06:00']];
    }

    public function testASeriesInUtcNamesNoZone(): void
    {
        $date = self::date('Yoga', '2027-03-15 17:00');
        $date->setRrule('FREQ=WEEKLY');

        $file = self::write([$date], [], 'UTC');

        self::assertStringContainsString("\r\nDTSTART:20270315T170000Z\r\n", $file);
        self::assertStringNotContainsString('VTIMEZONE', $file);
    }

    #[DataProvider('ends')]
    public function testTheEndOfASeriesIsWrittenLikeItsStart(bool $allDay, string $stored, string $written): void
    {
        $date = self::date('Yoga', $allDay ? '2027-03-15' : '2027-03-15 17:00');
        $date->setAllDay($allDay);
        $date->setRrule('FREQ=WEEKLY;UNTIL='.$stored);

        self::assertStringContainsString("\r\nRRULE:FREQ=WEEKLY;UNTIL=".$written."\r\n", self::write([$date], [], 'Europe/Berlin'));
    }

    /**
     * @return iterable<string, array{0: bool, 1: string, 2: string}>
     */
    public static function ends(): iterable
    {
        yield 'a day for a timed date is its last second there' => [false, '20270405', '20270405T215959Z'];
        yield 'a moment for a timed date stays' => [false, '20270405T160000Z', '20270405T160000Z'];
        yield 'a day for an all-day date stays' => [true, '20270405', '20270405'];
        yield 'a moment for an all-day date is the day it falls on there' => [true, '20270404T220000Z', '20270405'];
    }

    /** Whoever writes a title writes a title: no second event, no property, no line of its own. */
    #[DataProvider('hostileTexts')]
    public function testNoTextLeavesItsPlace(string $text): void
    {
        $date = self::date($text, '2027-01-14 17:00');
        $date->setDetail($text);
        $date->setPlace($text);
        $date->setContact($text);

        foreach ([self::write([$date], [], 'Europe/Berlin'), (new ProjectCalendarWriter(new MockClock('2026-12-29')))->feed($text, [$date], [], new \DateTimeZone('Europe/Berlin'))] as $file) {
            self::assertCount(1, self::readBack($file));
            self::assertCount(1, Reader::read($file)->select('VEVENT'));
            self::assertDoesNotMatchRegularExpression('/^(ATTENDEE|ORGANIZER|URL|ATTACH|X-EVIL|BEGIN:VALARM)/m', $file);
            self::assertSame(1, preg_match_all('/^BEGIN:VEVENT\r$/m', $file));
            self::assertDoesNotMatchRegularExpression('/[\x{2028}\x{2029}\x{85}]/u', $file, 'some readers end a line there');
            foreach (explode("\r\n", $file) as $line) {
                self::assertLessThanOrEqual(75, \strlen($line));
                self::assertTrue(mb_check_encoding($line, 'UTF-8'), 'a character is not cut in two');
            }
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function hostileTexts(): iterable
    {
        $second = 'END:VEVENT%sBEGIN:VEVENT%sUID:evil%sDTSTART:20270101T000000Z%sATTENDEE:mailto:x@example.com%sURL:https://evil.example';
        foreach (['CRLF' => "\r\n", 'LF' => "\n", 'CR' => "\r", 'NEL' => "\u{85}", 'LS' => "\u{2028}", 'PS' => "\u{2029}", 'an escaped one' => '\\n', 'a folded one' => "\r\n ", 'FF' => "\f"] as $name => $break) {
            yield $name => ['Tasting'.$break.str_replace('%s', $break, $second)];
        }
        yield 'long with emoji' => [str_repeat('👩‍👩‍👧 Übergabe, Schlüssel; ', 7)];
    }

    /** Beside the dates of a project, in the export and in the subscription; a file of dates stays a file of dates. */
    public function testATaskIsAWholeDayBesideTheDates(): void
    {
        $task = new ProjectItem(self::UUID, 1, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN, 'Pay the deposit', ProjectItem::SOURCE_MANUAL, 1);
        $task->setEndAt(new \DateTimeImmutable('2027-01-14 23:30', new \DateTimeZone('UTC')));
        $zone = new \DateTimeZone('Europe/Berlin');
        $writer = new ProjectCalendarWriter(new MockClock('2026-12-29'));

        self::assertStringNotContainsString('VEVENT', $writer->write([$task], [], $zone));

        $parts = $writer->head(ProjectCalendarWriter::firstOfASeries([$task]), $zone).$writer->events([$task], [], $zone).ProjectCalendarWriter::END;
        foreach ([$parts, $writer->feed('Kitchen', [$task], [], $zone)] as $file) {
            self::assertStringContainsString("\r\nDTSTART;VALUE=DATE:20270115\r\n", $file, 'the day it is in the zone');
            self::assertStringContainsString("\r\nTRANSP:TRANSPARENT\r\n", $file);
            self::assertStringNotContainsString('DTEND', $file);
            self::assertStringNotContainsString('VTIMEZONE', $file);
            self::assertSame([], Reader::read($file)->validate());
        }

        $task->setEndAt(new \DateTimeImmutable('2027-01-14', new \DateTimeZone('UTC')));
        $task->setAllDay(true);
        foreach ([$writer->events([$task], [], new \DateTimeZone('America/New_York')), $writer->feed('Kitchen', [$task], [], new \DateTimeZone('America/New_York'))] as $file) {
            self::assertStringContainsString("\r\nDTSTART;VALUE=DATE:20270114\r\n", $file, 'a day stays the day');
        }

        $task->setEndAt(null);
        self::assertSame('', $writer->events([$task], [], $zone));
        self::assertStringNotContainsString('VEVENT', $writer->feed('Kitchen', [$task], [], $zone));
    }

    /** One way to write an entry: the subscription and the export differ only in what the calendar says of itself. */
    public function testTheSubscriptionHoldsWhatTheExportHolds(): void
    {
        $task = new ProjectItem('0b8f0e0a-52a5-4b52-9d0c-1f2f3a4b5c6e', 1, ProjectItem::KIND_TASK, ProjectItem::STATE_OPEN, 'Pay the deposit', ProjectItem::SOURCE_MANUAL, 1);
        $task->setEndAt(new \DateTimeImmutable('2027-01-14 23:30', new \DateTimeZone('UTC')));
        $series = new ProjectItem('0b8f0e0a-52a5-4b52-9d0c-1f2f3a4b5c6f', 1, ProjectItem::KIND_DATE, ProjectItem::STATE_OPEN, 'Site meeting', ProjectItem::SOURCE_MANUAL, 1);
        $series->setStartAt(new \DateTimeImmutable('2027-03-15 17:00', new \DateTimeZone('UTC')));
        $series->setRrule('FREQ=WEEKLY;COUNT=4');
        $items = [self::date('Tasting', '2027-01-14 17:00'), $task, $series];
        $zone = new \DateTimeZone('Europe/Berlin');
        $writer = new ProjectCalendarWriter(new MockClock('2026-12-29'));

        $feed = $writer->feed("Kitchen,\nnew", $items, [], $zone);
        $file = $writer->head(ProjectCalendarWriter::firstOfASeries($items), $zone).$writer->events($items, [], $zone).ProjectCalendarWriter::END;

        $own = '/^(NAME|X-WR-CALNAME|X-PUBLISHED-TTL|REFRESH-INTERVAL).*\r\n/m';
        self::assertSame(4, preg_match_all($own, $feed));
        self::assertSame(0, preg_match_all($own, $file));
        self::assertSame($file, preg_replace($own, '', $feed));
        self::assertStringContainsString("\r\nX-WR-CALNAME:Kitchen\\, new\r\n", $feed);
        self::assertSame([], Reader::read($feed)->validate());
    }

    public function testTheStateAndTheNumberOfChangesAreInTheFile(): void
    {
        $date = self::date('Tasting', '2027-01-14 17:00', state: ProjectItem::STATE_PROPOSED);
        self::withId($date, 7);

        $event = self::readBack(self::write([$date], [7 => 3]))[0];

        self::assertSame('TENTATIVE', $event->status);
        self::assertSame('3', (string) $event->sequence);
    }

    public function testTheFileIsTheSameUntilTheDateChanges(): void
    {
        $date = self::date('Tasting', '2027-01-14 17:00');

        $first = self::write([$date]);

        self::assertSame($first, self::write([$date]));
        self::assertStringContainsString('LAST-MODIFIED:'.$date->getUpdated()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'), $first);
    }

    /** A title is what somebody typed or a model wrote: it cannot add a line of its own. */
    public function testTextCannotWriteAFieldOrAnEvent(): void
    {
        $date = self::date("Tasting\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nATTENDEE:mailto:x@example.com", '2027-01-14 17:00');
        $date->setDetail("a\r\nURL:https://example.com\x00\x1b[31m\\, \u{2028}");
        $date->setPlace("Room 1\nATTACH:https://example.com/x");

        $file = self::write([$date]);

        self::assertSame(1, preg_match_all('/^BEGIN:VEVENT\r$/m', $file));
        self::assertSame(0, preg_match('/^(ATTENDEE|URL|ATTACH)[:;]/m', $file));
        self::assertSame(0, preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $file));
        self::assertCount(1, self::readBack($file));
    }

    public function testNoLineIsLongerThan75BytesAndNoCharacterIsCut(): void
    {
        $title = str_repeat('Käsespätzle 🍽️ mit Röstzwiebeln ', 5);

        $file = self::write([self::date($title, '2027-01-14 17:00')]);

        foreach (explode("\r\n", $file) as $line) {
            self::assertLessThanOrEqual(75, \strlen($line));
            self::assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
        self::assertSame(trim($title), self::readBack($file)[0]->summary);
    }

    public function testSeveralDatesShareOneDescriptionOfTheZone(): void
    {
        $series = self::date('Yoga', '2027-03-15 17:00');
        $series->setRrule('FREQ=WEEKLY;COUNT=2');
        $second = self::date('Choir', '2026-12-01 18:00', uuid: '0b8f0e0a-52a5-4b52-9d0c-1f2f3a4b5c6e');
        $second->setRrule('FREQ=WEEKLY;COUNT=2');

        $file = self::write([$series, $second, self::date('Tasting', '2027-01-14 17:00', uuid: '0b8f0e0a-52a5-4b52-9d0c-1f2f3a4b5c6f')], [], 'Europe/Berlin');

        self::assertSame(1, substr_count($file, 'BEGIN:VTIMEZONE'));
        self::assertSame(3, substr_count($file, 'BEGIN:VEVENT'));
        self::assertSame([], Reader::read($file)->validate());
    }

    /**
     * @param list<ProjectItem> $dates
     * @param array<int, int>   $changes
     */
    private static function write(array $dates, array $changes = [], string $zone = 'UTC'): string
    {
        $file = (new ProjectCalendarWriter(new MockClock('2026-12-28 12:00')))->write($dates, $changes, new \DateTimeZone($zone));
        self::assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Synaplan//Projects//EN\r\n", $file);
        self::assertStringEndsWith("END:VCALENDAR\r\n", $file);

        return $file;
    }

    /**
     * @return list<Event>
     */
    private static function readBack(string $file): array
    {
        $calendar = new ICal(false, ['defaultTimeZone' => 'UTC', 'defaultSpan' => 5]);
        $calendar->initString($file);

        return array_values($calendar->events());
    }

    private static function date(string $title, string $start, ?string $end = null, string $state = ProjectItem::STATE_OPEN, string $uuid = self::UUID): ProjectItem
    {
        $utc = new \DateTimeZone('UTC');
        $date = new ProjectItem($uuid, 1, ProjectItem::KIND_DATE, $state, $title, ProjectItem::SOURCE_MANUAL, 1);
        $date->setStartAt(new \DateTimeImmutable($start, $utc));
        $date->setEndAt(null === $end ? null : new \DateTimeImmutable($end, $utc));

        return $date;
    }

    private static function withId(ProjectItem $item, int $id): void
    {
        (new \ReflectionProperty(ProjectItem::class, 'id'))->setValue($item, $id);
    }
}
