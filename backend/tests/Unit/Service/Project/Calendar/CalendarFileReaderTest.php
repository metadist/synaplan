<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Calendar;

use App\Service\Project\Calendar\CalendarEventGroup;
use App\Service\Project\Calendar\CalendarFileReader;
use App\Service\Project\Calendar\CalendarFileRefusal;
use App\Service\Project\Calendar\CalendarFileRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * What a calendar file from outside says, read without a project: the
 * hour of a zone the file describes itself, the count of its events
 * however its lines are folded, and a series nobody can follow.
 */
final class CalendarFileReaderTest extends TestCase
{
    private const NOW = '2026-12-28 12:00:00';

    /** The project is far from the file's zone, so an hour read in the project's zone shows. */
    private const PROJECT_ZONE = 'America/New_York';

    /** As Outlook writes a zone under a name of its own: central Europe, described from the year 1601 on. */
    private const OUTLOOK = "BEGIN:VTIMEZONE\nTZID:Customized Time Zone\nBEGIN:STANDARD\nDTSTART:16011028T030000\nRRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10\nTZOFFSETFROM:+0200\nTZOFFSETTO:+0100\nEND:STANDARD\nBEGIN:DAYLIGHT\nDTSTART:16010325T020000\nRRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=3\nTZOFFSETFROM:+0100\nTZOFFSETTO:+0200\nEND:DAYLIGHT\nEND:VTIMEZONE\n";

    #[DataProvider('hours')]
    public function testAZoneTheFileDescribesGivesTheHourOfItsClock(string $zone, string $start, string $utc): void
    {
        $groups = $this->read(self::calendar($zone, "UID:a\nSUMMARY:A\nDTSTART;TZID=".$start));

        self::assertCount(1, $groups);
        self::assertSame($utc, $groups[0]->whole?->span->startAt?->format('Y-m-d H:i'));
        self::assertTrue($groups[0]->whole->span->zoneKnown);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hours(): iterable
    {
        $name = 'Customized Time Zone';
        yield 'summer' => [self::OUTLOOK, $name.':20270715T100000', '2027-07-15 08:00'];
        yield 'winter' => [self::OUTLOOK, $name.':20270115T100000', '2027-01-15 09:00'];
        yield 'the day the clocks go forward' => [self::OUTLOOK, $name.':20270328T100000', '2027-03-28 08:00'];
        yield 'the day before' => [self::OUTLOOK, $name.':20270327T100000', '2027-03-27 09:00'];
        yield 'the day the clocks go back' => [self::OUTLOOK, $name.':20271031T100000', '2027-10-31 09:00'];
        yield 'the day before that' => [self::OUTLOOK, $name.':20271030T100000', '2027-10-30 08:00'];
        yield 'far ahead' => [self::OUTLOOK, $name.':20990715T100000', '2099-07-15 08:00'];
        yield 'a name with a colon, in quotes' => [
            str_replace($name, 'tzone://Microsoft/Custom', self::OUTLOOK),
            '"tzone://Microsoft/Custom":20270715T100000',
            '2027-07-15 08:00',
        ];
        yield 'the time of day once more in the rule, as Lotus Notes writes it' => [
            str_replace('RRULE:FREQ=YEARLY;', 'RRULE:FREQ=YEARLY;BYMINUTE=0;BYHOUR=2;', self::OUTLOOK),
            $name.':20270715T100000',
            '2027-07-15 08:00',
        ];
        yield 'a clock that changed once and for all' => [
            "BEGIN:VTIMEZONE\nTZID:Made Up\nBEGIN:STANDARD\nDTSTART:19700101T000000\nTZOFFSETFROM:+0300\nTZOFFSETTO:+0300\nEND:STANDARD\nBEGIN:STANDARD\nDTSTART:20270601T000000\nTZOFFSETFROM:+0300\nTZOFFSETTO:+0500\nEND:STANDARD\nEND:VTIMEZONE\n",
            'Made Up:20270715T100000',
            '2027-07-15 05:00',
        ];
        yield 'two parts from the same moment: the first one counts' => [
            "BEGIN:VTIMEZONE\nTZID:Made Up\nBEGIN:STANDARD\nDTSTART:19700101T000000\nTZOFFSETFROM:+0300\nTZOFFSETTO:+0300\nEND:STANDARD\nBEGIN:STANDARD\nDTSTART:19700101T000000\nTZOFFSETFROM:+0300\nTZOFFSETTO:+0500\nEND:STANDARD\nEND:VTIMEZONE\n",
            'Made Up:20270715T100000',
            '2027-07-15 07:00',
        ];
    }

    /** Its time is read in the project's zone, and the date says so. */
    #[DataProvider('descriptionsNobodyCanFollow')]
    public function testAZoneWhoseDescriptionCannotBeFollowedIsAZoneNobodyKnows(string $zone): void
    {
        $groups = $this->read(self::calendar($zone, "UID:a\nSUMMARY:A\nDTSTART;TZID=Customized Time Zone:20270715T100000"));

        self::assertCount(1, $groups);
        self::assertSame('2027-07-15 14:00', $groups[0]->whole?->span->startAt?->format('Y-m-d H:i'));
        self::assertFalse($groups[0]->whole->span->zoneKnown);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function descriptionsNobodyCanFollow(): iterable
    {
        yield 'a day that never comes' => [str_replace('BYDAY=-1SU;BYMONTH=10', 'BYMONTH=2;BYMONTHDAY=30', self::OUTLOOK)];
        yield 'a rule that is not yearly' => [str_replace('FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10', 'FREQ=MONTHLY', self::OUTLOOK)];
        yield 'a clock that is no offset' => [str_replace('TZOFFSETTO:+0100', 'TZOFFSETTO:soon', self::OUTLOOK)];
        yield 'a part without a start' => [str_replace("DTSTART:16011028T030000\n", '', self::OUTLOOK)];
        yield 'no part at all' => ["BEGIN:VTIMEZONE\nTZID:Customized Time Zone\nEND:VTIMEZONE\n"];
        yield 'a time before its first part' => [str_replace(['1601', 'RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10', 'RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=3'], ['2050', 'RDATE:20501028T030000', 'RDATE:20500325T020000'], self::OUTLOOK)];
    }

    #[DataProvider('folds')]
    public function testEveryEventCountsHoweverItsLinesAreFolded(string $begin): void
    {
        $file = static fn (int $events): string => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n".implode('', array_map(
            static fn (int $i): string => $begin."\r\nUID:".$i."@example.com\r\nSUMMARY:Date\r\nDTSTART:20270104T100000Z\r\nEND:VEVENT\r\n",
            range(1, $events),
        ))."END:VCALENDAR\r\n";

        self::assertCount(3, $this->read($file(3), 3), 'what is counted is what is read');

        try {
            $this->read($file(4), 3);
            self::fail('four events passed a limit of three');
        } catch (CalendarFileRefused $refused) {
            self::assertSame(CalendarFileRefusal::TooMany, $refused->reason);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function folds(): iterable
    {
        yield 'unfolded' => ['BEGIN:VEVENT'];
        yield 'folded' => ["BEGIN:VE\r\n VENT"];
        yield 'folded with a tab' => ["BEGIN:VE\r\n\tVENT"];
        yield 'folded with a line feed alone' => ["BE\n GIN:VEVENT"];
        yield 'folded with a carriage return alone' => ["BE\r GIN:VEVENT"];
        yield 'folded over an empty line' => ["BE\n\n GIN:VEVENT"];
        yield 'folded over empty lines of both kinds' => ["BE\r\n\r\n\n\r\tGIN:VEVENT"];
        yield 'folded letter by letter' => [implode("\r\n ", str_split('BEGIN:VEVENT'))];
        yield 'in small letters' => ['begin:vevent'];
    }

    /** One event nobody can follow does not take the others along, and never the whole file. */
    #[DataProvider('seriesNobodyCanFollow')]
    public function testASeriesThatCannotBeFollowedIsLeftOut(string $event): void
    {
        $groups = $this->read(self::calendar('', $event, "UID:good@example.com\nSUMMARY:Good\nDTSTART:20270116T100000Z"));

        self::assertSame(['good@example.com'], array_map(static fn (CalendarEventGroup $group): string => $group->uid, $groups));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function seriesNobodyCanFollow(): iterable
    {
        $event = "UID:odd@example.com\nSUMMARY:Odd\nDTSTART;TZID=Europe/Berlin:20270115T100000\n";
        yield 'it ends on the 99th of the 13th month' => [$event.'RRULE:FREQ=DAILY;UNTIL=20271399T235959'];
        yield 'it ends at 25 o\'clock' => [$event.'RRULE:FREQ=DAILY;UNTIL=20270101T250000'];
        yield 'its next date is after the last year' => ["UID:odd@example.com\nSUMMARY:Odd\nDTSTART:21001231T100000Z\nEXDATE:21001231T100000Z\nRRULE:FREQ=DAILY"];
    }

    /** Thirty years from now, not from the day the server was started or the test was written. */
    public function testTheNextDateOfASeriesIsLookedForFromTheClockOn(): void
    {
        $groups = $this->read(self::calendar('', "UID:a\nSUMMARY:A\nDTSTART:19900701T100000Z\nRRULE:FREQ=YEARLY"), 500, '2060-06-01 12:00:00');

        self::assertSame('2060-07-01 10:00', $groups[0]->next?->span->startAt?->format('Y-m-d H:i'));
    }

    /** Past extra dates by the thousand: only the one that comes next is read with its texts. */
    public function testOfManyExtraDatesTheNextOneIsTaken(): void
    {
        $days = array_map(static fn (int $day): string => (new \DateTimeImmutable('2026-01-01 10:00', new \DateTimeZone('UTC')))->modify($day.' days')->format('Ymd\THis'), range(0, 1999));
        $days = array_reverse($days);
        $lines = implode("\n", array_map(static fn (array $part): string => 'RDATE;TZID=Customized Time Zone:'.implode(',', $part), array_chunk($days, 100)));

        $groups = $this->read(self::calendar(self::OUTLOOK, "UID:a\nSUMMARY:A\nDTSTART;TZID=Customized Time Zone:20260101T100000\n".$lines));

        self::assertNull($groups[0]->whole, 'extra dates are no rule the board holds');
        self::assertSame('2026-12-29 09:00', $groups[0]->next?->span->startAt?->format('Y-m-d H:i'));
    }

    /**
     * @return list<CalendarEventGroup>
     */
    private function read(string $file, int $maxEvents = 500, string $now = self::NOW): array
    {
        return (new CalendarFileReader(new MockClock(new \DateTimeImmutable($now, new \DateTimeZone('UTC')))))
            ->read($file, new \DateTimeZone(self::PROJECT_ZONE), $maxEvents);
    }

    private static function calendar(string $zones, string ...$events): string
    {
        return "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Example//Calendar 1.0//EN\n".$zones."BEGIN:VEVENT\n".implode("\nEND:VEVENT\nBEGIN:VEVENT\n", $events)."\nEND:VEVENT\nEND:VCALENDAR\n";
    }
}
