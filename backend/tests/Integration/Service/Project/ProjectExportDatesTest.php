<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\Calendar\CalendarEvent;
use App\Service\Project\Calendar\CalendarEventGroup;
use App\Service\Project\Calendar\CalendarFileReader;
use App\Service\Project\Export\ProjectExport;
use App\Service\Project\Item\ProjectItemSnapshot;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use ICal\ICal;
use Sabre\VObject\Reader;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * `dates.ics` of the export (`03` §22, G36): the dates of the board, the
 * open tasks with a due day and nothing else, read back by the parser that takes calendar files in and by
 * a second one that shares no code with the writer.
 */
final class ProjectExportDatesTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel(['debug' => false]);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-export-dates');
        $this->project = $this->newProject($this->owner);
        $this->project->setTimezone('Europe/Berlin');
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testOnlyWhatIsOnTheBoardAndThePersonSeesIsInIt(): void
    {
        $member = $this->newUser('project-export-dates-member');
        $member->setUserDetails(['full_name' => $member->getMail()]);
        $mail = $this->newProjectFile($this->project, 'SECRET mail.eml', MailFileIntake::SOURCE);
        $invitation = $this->newProjectFile($this->project, 'SECRET invite.ics', MailFileIntake::SOURCE, (string) $mail->getId(), 'ics', '');
        $asked = json_encode(['fields' => ['title' => 'SECRET later'], 'stage' => 0, 'messageId' => 0, 'fileId' => $invitation->getId()], \JSON_THROW_ON_ERROR);
        $ids = $this->newProjectItems($this->project, [
            self::item('Handover', '2027-01-10 08:00:00', ['BENDAT' => '2027-01-10 09:00:00', 'BDETAIL' => 'Bring the keys', 'BCONTACT' => 'Mr Vogt']),
            self::item('Kick-off', '2026-11-02 08:00:00', ['BSTATE' => 'done']),
            self::item('From a mail', '2027-01-11 08:00:00', ['BSOURCEKIND' => 'file', 'BSOURCEID' => $invitation->getId(), 'BPROPOSAL' => $asked, 'BCREATEDBY' => $member->getId()]),
            self::item('My own private date', '2027-01-12 08:00:00', ['BVISIBILITY' => 'private']),
            self::item('SECRET idea', '2027-01-13 08:00:00', ['BSTATE' => 'proposed']),
            self::item('SECRET dropped', '2027-01-14 08:00:00', ['BSTATE' => 'dropped']),
            self::item('SECRET private date', '2027-01-15 08:00:00', ['BVISIBILITY' => 'private', 'BCREATEDBY' => $member->getId()]),
            self::task('SECRET done task', ['BSTATE' => 'done']),
            self::task('SECRET proposed task', ['BSTATE' => 'proposed']),
            self::task('SECRET dropped task', ['BSTATE' => 'dropped']),
            self::task('SECRET task without a due day', ['BENDAT' => null]),
            self::task('SECRET private task', ['BVISIBILITY' => 'private', 'BCREATEDBY' => $member->getId()]),
            self::task('Task from a mail', ['BSOURCEKIND' => 'file', 'BSOURCEID' => $invitation->getId(), 'BPROPOSAL' => $asked, 'BCREATEDBY' => $member->getId()]),
            self::task('My own private task', ['BVISIBILITY' => 'private']),
            ['BKIND' => 'cost', 'BTITLE' => 'SECRET cost', 'BAMOUNT' => '1'],
        ]);
        $this->newProjectItems($this->newProject($this->owner, 'SECRET bath'), [self::item('SECRET bath', '2027-01-10 08:00:00'), self::task('SECRET bath task')]);

        $file = $this->dates();

        self::assertDoesNotMatchRegularExpression('/SECRET|@|\.ics|\.eml/', $file);
        self::assertSame(['Handover', 'Kick-off', 'From a mail', 'My own private date', 'Task from a mail', 'My own private task'], array_map(static fn (CalendarEvent $event): string => $event->words->title, self::events($file)));
        // The UID is the id the item has in project.json, so both can be put together.
        $uuids = $this->em->getConnection()->fetchFirstColumn('SELECT BUUID FROM BPROJECTITEMS WHERE BID IN (?, ?, ?, ?, ?, ?) ORDER BY BID', [...\array_slice($ids, 0, 4), $ids[12], $ids[13]]);
        self::assertSame($uuids, array_map(static fn (CalendarEvent $event): string => $event->uid, self::events($file)));
        self::assertSame(6, substr_count($file, "\r\nSTATUS:CONFIRMED\r\n"));
        self::assertStringContainsString("\r\nCONTACT:Mr Vogt\r\n", $file);
    }

    /** RFC 5545 asks for at least one entry; `costs.csv` is left out in the same way. */
    public function testAProjectWithoutADateOrADueDayOnTheBoardHasNoCalendar(): void
    {
        $this->newProjectItems($this->project, [
            self::item('Only an idea', '2027-01-13 08:00:00', ['BSTATE' => 'proposed']),
            self::task('Some day', ['BENDAT' => null]),
            self::task('Paid', ['BSTATE' => 'done']),
        ]);

        self::assertNull($this->calendar());
    }

    /** The same entry as in the subscription: a whole day, on which nobody is busy because of it. */
    public function testAnOpenTaskIsAWholeDayOnTheDayItIsDueInTheProject(): void
    {
        $this->newProjectItems($this->project, [
            self::task('Pay the deposit', ['BDETAIL' => 'By transfer', 'BCONTACT' => 'Mr Vogt']),
            self::task('Call before midnight', ['BENDAT' => '2027-01-14 22:59:00', 'BALLDAY' => 0]),
            self::task('Call after midnight', ['BENDAT' => '2027-01-14 23:00:00', 'BALLDAY' => 0]),
        ]);

        $file = $this->dates();

        self::assertSame([
            ['Pay the deposit', '2027-01-16', null, true],
            ['Call before midnight', '2027-01-14', null, true],
            ['Call after midnight', '2027-01-15', null, true],
        ], array_map(static fn (CalendarEvent $event): array => [$event->words->title, $event->span->startAt?->format('Y-m-d'), $event->span->endAt?->format('Y-m-d'), $event->span->allDay], self::events($file)));
        self::assertSame(3, substr_count($file, "\r\nTRANSP:TRANSPARENT\r\n"));
        self::assertStringContainsString("\r\nDESCRIPTION:By transfer\r\nCONTACT:Mr Vogt\r\n", $file);
        self::assertDoesNotMatchRegularExpression('/DTEND|VTIMEZONE|RRULE/', $file);
        self::assertSame([], Reader::read($file)->validate());

        $this->project->setTimezone('America/New_York');
        $this->em->flush();
        preg_match_all('/^DTSTART;VALUE=DATE:(\d+)\r$/m', $this->dates(), $days);
        self::assertSame(['20270116', '20270114', '20270114'], $days[1], 'a day stays the day, a moment falls on the day it is there');
    }

    public function testDaysSeriesAndTheClockChangeSurvive(): void
    {
        $this->newProjectItems($this->project, [
            self::item('Trade fair', '2027-03-26 00:00:00', ['BENDAT' => '2027-03-28 00:00:00', 'BALLDAY' => 1]),
            self::item('Yoga', '2027-03-15 17:00:00', ['BENDAT' => '2027-03-15 18:00:00', 'BRRULE' => 'FREQ=WEEKLY;BYDAY=MO;COUNT=4']),
            self::item('Moved yoga', '2027-03-24 17:00:00'),
            self::item('Birthday', '2027-05-04 00:00:00', ['BALLDAY' => 1, 'BRRULE' => 'FREQ=YEARLY']),
        ]);

        $file = $this->dates();

        $read = array_map(static fn (CalendarEvent $event): array => [
            $event->words->title, $event->span->startAt?->format('Y-m-d H:i'), $event->span->endAt?->format('Y-m-d H:i'), $event->span->allDay, $event->rrule, $event->fromSeries,
        ], self::events($file));
        self::assertSame([
            ['Trade fair', '2027-03-26 00:00', '2027-03-28 00:00', true, null, false],
            ['Yoga', '2027-03-15 17:00', '2027-03-15 18:00', false, 'FREQ=WEEKLY;BYDAY=MO;COUNT=4', false],
            ['Moved yoga', '2027-03-24 17:00', null, false, null, false],
            ['Birthday', '2027-05-04 00:00', null, true, 'FREQ=YEARLY', false],
        ], $read);
        self::assertSame([], Reader::read($file)->validate());
        // Six in the evening in Berlin before and after the clocks change on 28 March.
        $yoga = [];
        foreach ((new ICal(false, ['defaultTimeZone' => 'UTC', 'defaultSpan' => 5]))->initString($file)->events() as $event) {
            if ('Yoga' === $event->summary) {
                $yoga[] = gmdate('Y-m-d H:i', (int) $event->additionalProperties['dtstart_array'][2]);
            }
        }
        self::assertSame(['2027-03-15 17:00', '2027-03-22 17:00', '2027-03-29 16:00', '2027-04-05 16:00'], $yoga);
    }

    /** `CET` is an abbreviation without summer time for PHP; the project means the place. */
    public function testASeriesInAZoneByAnOlderNameKeepsItsSummerTime(): void
    {
        $this->project->setTimezone('CET');
        $this->em->flush();
        $this->newProjectItems($this->project, [self::item('Yoga', '2027-03-15 17:00:00', ['BRRULE' => 'FREQ=WEEKLY;BYDAY=MO;COUNT=4'])]);

        $file = $this->dates();

        self::assertStringContainsString("\r\nDTSTART;TZID=Europe/Brussels:20270315T180000\r\n", $file);
        self::assertStringContainsString("\r\nBEGIN:DAYLIGHT\r\n", $file);
    }

    public function testATitleCannotWriteASecondEvent(): void
    {
        $this->newProjectItems($this->project, [self::item(
            "Tasting\r\nEND:VEVENT\r\nEND:VCALENDAR\r\nBEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Forged\r\nATTENDEE:mailto:x",
            '2027-01-10 08:00:00',
            ['BDETAIL' => "a\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:forged", 'BCONTACT' => "b\nATTACH:https://example.com/x"],
        )]);

        $file = $this->dates();

        self::assertSame([1, 1], [preg_match_all('/^BEGIN:VCALENDAR\r$/m', $file), preg_match_all('/^BEGIN:VEVENT\r$/m', $file)]);
        self::assertSame(0, preg_match('/^(ATTENDEE|ATTACH|SUMMARY:Forged|UID:forged)/m', $file));
        self::assertCount(1, self::events($file));
    }

    /** The items are read 500 at a time; the file is one calendar all the same. */
    public function testMoreDatesThanAreReadAtOnceAreOneCalendar(): void
    {
        $dates = array_fill(0, 1200, self::item('Tasting', '2027-01-10 08:00:00'));
        $dates[3] = self::item('Later series', '2027-06-07 08:00:00', ['BRRULE' => 'FREQ=WEEKLY;COUNT=3']);
        $dates[1199] = self::item('Early series', '2015-02-02 08:00:00', ['BRRULE' => 'FREQ=WEEKLY']);
        $ids = $this->newProjectItems($this->project, $dates);
        $last = $this->em->find(ProjectItem::class, $ids[1199]) ?? throw new \LogicException('The date is gone.');
        $before = ProjectItemSnapshot::of($last);
        $before['startAt'] = '2015-02-01 08:00:00';
        $this->em->persist(new ProjectItemLog((int) $this->project->getId(), $ids[1199], ProjectItemLog::ACTION_UPDATED, $before, (int) $this->owner->getId()));
        $this->em->flush();
        $this->em->detach($last);

        $file = $this->dates();

        self::assertSame([1, 1, 1200, 1], array_map(static fn (string $line): int => substr_count($file, $line."\r\n"), ['BEGIN:VCALENDAR', 'BEGIN:VTIMEZONE', 'BEGIN:VEVENT', 'END:VCALENDAR']));
        self::assertLessThan(strpos($file, 'BEGIN:VEVENT'), strpos($file, 'BEGIN:VTIMEZONE'));
        self::assertSame(1, substr_count($file, "\r\nSEQUENCE:1\r\n"));
        self::assertSame([], Reader::read($file)->validate());
        // The zone is described from the earliest series on, though that one is read last.
        self::assertMatchesRegularExpression('/BEGIN:VTIMEZONE.*?DTSTART:201[45]\d{4}T.*?END:VTIMEZONE/s', $file);
    }

    private function dates(): string
    {
        return $this->calendar() ?? self::fail('There is no dates.ics.');
    }

    private function calendar(): ?string
    {
        $spool = static::getContainer()->get(ProjectExport::class)->collect($this->project, $this->owner, null, null);
        foreach ($spool->entries() as $entry) {
            if ('dates.ics' === $entry['path']) {
                return (string) stream_get_contents($spool->open($entry));
            }
        }

        return null;
    }

    /**
     * @return list<CalendarEvent>
     */
    private static function events(string $file): array
    {
        $groups = (new CalendarFileReader(new MockClock('2026-10-01 12:00')))->read($file, new \DateTimeZone('Europe/Berlin'), 500);

        return array_map(static fn (CalendarEventGroup $group): CalendarEvent => $group->whole ?? self::fail('An event was not taken over as it is.'), $groups);
    }

    /**
     * An open task that is due on a day.
     *
     * @param array<string, int|string|null> $more
     *
     * @return array<string, int|string|null>
     */
    private static function task(string $title, array $more = []): array
    {
        return ['BTITLE' => $title, 'BENDAT' => '2027-01-16 00:00:00', 'BALLDAY' => 1, ...$more];
    }

    /**
     * @param array<string, int|string|null> $more
     *
     * @return array<string, int|string|null>
     */
    private static function item(string $title, string $start, array $more = []): array
    {
        return ['BKIND' => 'date', 'BTITLE' => $title, 'BSTARTAT' => $start, ...$more];
    }
}
