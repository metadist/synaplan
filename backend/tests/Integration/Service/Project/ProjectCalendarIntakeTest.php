<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\File;
use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ProjectFileRepository;
use App\Repository\ProjectItemRepository;
use App\Service\File\FileStorageService;
use App\Service\File\Mail\MailFileIntake;
use App\Service\Project\Board\ProjectBoardFileDispatcher;
use App\Service\Project\Board\ProjectBoardFileReader;
use App\Service\Project\Board\ProjectBoardFileReading;
use App\Service\Project\Board\ProjectBoardFileWriter;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\Calendar\CalendarFileNotStored;
use App\Service\Project\Calendar\ProjectCalendarFiles;
use App\Service\Project\Export\ProjectExport;
use App\Service\Project\Item\ProjectItemAnswers;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\Item\ProjectItemSnapshot;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The file part of Gate G35. The corpus in `Fixtures/calendar/` holds one
 * gold file per case, written by hand from what the calendar files say: the
 * files read one after another, the answers between them, and every date the
 * project has after each step.
 */
final class ProjectCalendarIntakeTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ProjectFixturesTrait;

    private const CORPUS = __DIR__.'/../../../Fixtures/calendar';
    private const NOW = '2026-12-28 12:00:00';

    private EntityManagerInterface $em;

    /** @var list<string> */
    private array $written = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->rollback();
        array_map(unlink(...), $this->written);
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    /**
     * @param list<array<string, mixed>> $steps
     */
    #[DataProvider('corpus')]
    public function testEveryCaseOfTheCorpusGivesItsGoldDates(string $zone, array $steps): void
    {
        $project = $this->project($zone);
        $held = [];
        foreach ($steps as $number => $step) {
            if (isset($step['read'])) {
                $this->read($project, (string) file_get_contents(self::CORPUS.'/'.$step['read']));
                $held = $step['dates'];
            } else {
                $this->answer($project, $step);
                continue;
            }
            self::assertDates($held, $this->dates($project), \sprintf('step %d, %s', $number + 1, $step['read']));
        }
    }

    /**
     * @return iterable<string, array{string, list<array<string, mixed>>}>
     */
    public static function corpus(): iterable
    {
        foreach (glob(self::CORPUS.'/*.json') ?: [] as $path) {
            $case = json_decode((string) file_get_contents($path), true, 32, \JSON_THROW_ON_ERROR);
            yield basename($path, '.json') => [$case['zone'], $case['steps']];
        }
    }

    public function testTheCorpusHoldsAtLeastFortyEvents(): void
    {
        $events = array_map(static fn (string $path): int => substr_count((string) file_get_contents($path), 'BEGIN:VEVENT'), glob(self::CORPUS.'/*.ics') ?: []);

        self::assertGreaterThanOrEqual(40, array_sum($events));
    }

    public function testADateOfTheProjectWrittenOutAndReadInAgainIsNoSecondDateAndNoProposal(): void
    {
        $project = $this->project();
        $single = $this->own($project, ['title' => 'Menu tasting', 'detail' => "Two lines,\nand a comma", 'startAt' => '2027-01-14T18:00', 'endAt' => '2027-01-14T19:30', 'place' => 'Gasthaus Krone; back room']);
        $weekly = $this->own($project, ['title' => 'Yoga', 'startAt' => '2027-03-15T18:00', 'rrule' => 'FREQ=WEEKLY;COUNT=5']);
        $until = $this->own($project, ['title' => 'Course', 'startAt' => '2027-03-15T18:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO;UNTIL=20270405']);
        $days = $this->own($project, ['title' => 'Trade fair', 'startAt' => '2027-03-26', 'endAt' => '2027-03-29', 'allDay' => true]);
        $noEnd = $this->own($project, ['title' => 'Call', 'startAt' => '2027-07-05T09:00', 'endAt' => '2027-07-05T09:00']);
        $before = $this->dates($project);

        foreach ([$single, $weekly, $until, $days, $noEnd] as $date) {
            $this->read($project, $this->writtenOut($project, $date));
        }

        self::assertSame($before, $this->dates($project));
    }

    public function testADateFromAFileWrittenOutAndReadInAgainIsNoSecondDateAndNoProposal(): void
    {
        $project = $this->project();
        foreach (['outlook-invitation.ics', 'all-day-several-days.ics', 'series-the-board-holds.ics', 'series-with-exceptions.ics'] as $file) {
            $this->read($project, (string) file_get_contents(self::CORPUS.'/'.$file));
        }
        $this->answer($project, ['answer' => 'yes']);
        $before = $this->dates($project);
        self::assertCount(7, $before);

        foreach ($this->items($project) as $date) {
            $this->read($project, $this->writtenOut($project, $date));
        }

        self::assertSame($before, $this->dates($project));
    }

    /** In any state, and also when the day in the file was changed: it is still that task. */
    public function testATaskThatWentOutWithTheExportComesBackAsNothingNew(): void
    {
        $project = $this->project();
        $tasks = [];
        foreach (['Pay the deposit' => ['dueAt' => '2027-01-16', 'allDay' => true], 'Call the caterer' => ['dueAt' => '2027-01-15T18:00'], 'Book the band' => ['dueAt' => '2027-01-17', 'allDay' => true]] as $title => $due) {
            $tasks[] = $this->own($project, ['kind' => 'task', 'title' => $title, ...$due]);
        }
        $file = $this->exported($project);
        self::assertSame(3, substr_count($file, "BEGIN:VEVENT\r\n"));
        $service = static::getContainer()->get(ProjectItemService::class);
        $service->update($project, $tasks[1]->getUuid(), $project->getUserId(), ['state' => 'done']);
        $service->update($project, $tasks[2]->getUuid(), $project->getUserId(), ['state' => 'dropped']);
        $before = array_map(ProjectItemSnapshot::of(...), $tasks);

        $row = $this->read($project, $file);
        $this->read($project, str_replace(['20270116', 'SEQUENCE:0', $tasks[0]->getUuid()], ['20270120', 'SEQUENCE:5', strtoupper($tasks[0]->getUuid())], $file));

        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $row->getCalendarOutcome());
        self::assertSame([], $this->dates($project));
        self::assertSame($before, array_map(ProjectItemSnapshot::of(...), $tasks));
    }

    /** A calendar file has days and no tasks: elsewhere the day is proposed, and the person decides. */
    public function testATaskOfAnotherProjectIsProposedAsTheDayItIsDue(): void
    {
        $project = $this->project();
        $this->own($project, ['kind' => 'task', 'title' => 'Pay the deposit', 'dueAt' => '2027-01-16', 'allDay' => true]);
        $this->own($project, ['kind' => 'task', 'title' => 'Long over', 'dueAt' => '2026-12-01', 'allDay' => true]);
        $other = $this->project();

        $file = $this->exported($project);
        $this->read($other, $file);
        $this->read($other, $file);

        $dates = $this->dates($other);
        self::assertCount(1, $dates);
        self::assertSame(['Pay the deposit', '2027-01-16', null, true, 'proposed'], [$dates[0]['title'], $dates[0]['start'], $dates[0]['end'], $dates[0]['allDay'], $dates[0]['state']]);
    }

    /** What another member keeps private is not given away by an event that is left out. */
    public function testATaskThePersonDoesNotSeeHoldsNothingBack(): void
    {
        $project = $this->project();
        [$hidden] = $this->newProjectItems($project, [['BTITLE' => 'Surprise', 'BVISIBILITY' => 'private', 'BCREATEDBY' => $this->newUser('project-calendar-other')->getId()]]);
        $uuid = (string) $this->em->getConnection()->fetchOne('SELECT BUUID FROM BPROJECTITEMS WHERE BID = ?', [$hidden]);

        $this->read($project, self::calendar("UID:{$uuid}\nDTSTAMP:20261220T000000Z\nSUMMARY:Party\nDTSTART;VALUE=DATE:20270104"));

        self::assertSame(['Party'], array_column($this->dates($project), 'title'));
    }

    public function testTheWrittenFileChangedByHandIsOneProposedChange(): void
    {
        $project = $this->project();
        $date = $this->own($project, ['title' => 'Menu tasting', 'startAt' => '2027-01-14T18:00']);
        $file = str_replace(['DTSTART:20270114T170000Z', 'SEQUENCE:0'], ['DTSTART:20270114T180000Z', 'SEQUENCE:1'], $this->writtenOut($project, $date));

        $this->read($project, $file);
        $this->read($project, $file);

        $dates = $this->dates($project);
        self::assertCount(1, $dates);
        self::assertSame('2027-01-14T17:00Z', $dates[0]['start'], 'nothing changes without a yes');
        self::assertSame('2027-01-14T18:00:00+00:00', $dates[0]['change']['startAt']);
    }

    /** The organiser's next version still finds the date after it went out under its own id. */
    public function testADateWrittenOutKeepsTheEventItCameWith(): void
    {
        $project = $this->project();
        $this->read($project, (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.first.ics'));
        $this->answer($project, ['answer' => 'yes']);
        $this->read($project, $this->writtenOut($project, $this->items($project)[0]));

        $this->read($project, (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.moved.ics'));

        $dates = $this->dates($project);
        self::assertCount(1, $dates);
        self::assertSame('2027-01-15T18:00:00+00:00', $dates[0]['change']['startAt']);
    }

    public function testFiveHundredEventsAreAllProposedAndOneMoreIsRefused(): void
    {
        $project = $this->project();

        $row = $this->read($project, self::events(500));
        self::assertSame(ProjectFile::CALENDAR_READ, $row->getCalendarOutcome());
        self::assertCount(500, $this->dates($project));
        self::assertSame(500, $this->createdNotes($project), 'every date has the note that it was added');

        $other = $this->project();
        $row = $this->read($other, self::events(501));
        self::assertSame('tooMany', $row->getCalendarOutcome());
        self::assertSame([], $this->dates($other));
    }

    public function testTheOperatorSetsHowManyEventsAFileMayHold(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'PROJECTS', 'CALENDAR_FILE_MAX_EVENTS', '3');

        self::assertSame('tooMany', $this->read($this->project(), self::events(4))->getCalendarOutcome());
        self::assertSame(ProjectFile::CALENDAR_READ, $this->read($this->project(), self::events(3))->getCalendarOutcome());
    }

    #[DataProvider('hostile')]
    public function testAHostileFileIsRefusedOrBoundedAndNothingComesOfIt(string $file, string $outcome): void
    {
        $project = $this->project();
        $memory = memory_get_usage();
        memory_reset_peak_usage();
        $started = hrtime(true);

        $row = $this->read($project, $file);

        self::assertSame($outcome, $row->getCalendarOutcome());
        self::assertSame([], $this->dates($project));
        self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9, 'seconds');
        self::assertLessThan(64, (memory_get_peak_usage() - $memory) >> 20, 'MB');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostile(): iterable
    {
        yield '10 MB of letters' => [str_repeat('A', 10 << 20), 'tooMany'];
        yield '10 MB inside one event' => ["BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:a\nDTSTART:20270101T100000Z\nDESCRIPTION:".str_repeat('A', 10 << 20)."\nEND:VEVENT\nEND:VCALENDAR\n", 'tooMany'];
        yield '100,000 events' => [self::events(100_000), 'tooMany'];
        yield 'a repetition every second since 1970' => [self::calendar("UID:a\nSUMMARY:A\nDTSTART:19700101T000000Z\nRRULE:FREQ=SECONDLY"), 'nothing'];
        $zone = static fn (string $parts): string => "BEGIN:VTIMEZONE\nTZID:Made Up\n".$parts."END:VTIMEZONE\n";
        $yearly = "BEGIN:STANDARD\nDTSTART:16011028T030000\nRRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10\nTZOFFSETFROM:+0200\nTZOFFSETTO:+0100\nEND:STANDARD\n";
        $once = implode('', array_map(static fn (int $i): string => \sprintf("BEGIN:STANDARD\nDTSTART:%d0101T000000\nTZOFFSETFROM:+0100\nTZOFFSETTO:+0%d00\nEND:STANDARD\n", 1000 + $i, $i % 10), range(1, 1000)));
        $past = static fn (int $i): string => (new \DateTimeImmutable('2000-01-01 00:00', new \DateTimeZone('UTC')))->modify($i.' hours')->format('Ymd\THis');
        yield 'a time zone in 6,000 parts that each hold since 1601' => [
            self::inZone($zone(str_repeat($yearly, 6000)), self::calendar("UID:a\nSUMMARY:A\nDTSTART;TZID=Made Up:20270115T100000")),
            'tooMany',
        ];
        yield 'a time zone in 1,000 parts and 400 past events in it' => [
            self::inZone($zone($once), self::calendar(...array_map(static fn (int $i): string => 'UID:'.$i."\nSUMMARY:A\nDTSTART;TZID=Made Up:".$past($i), range(1, 400)))),
            'nothing',
        ];
        yield '19,000 extra dates in a time zone of 1,000 parts' => [
            self::inZone($zone($once), self::calendar("UID:a\nSUMMARY:A\nDTSTART;TZID=Made Up:20000101T000000\n".implode("\n", array_map(
                static fn (int $line): string => 'RDATE;TZID=Made Up:'.implode(',', array_map($past, range($line * 1900 + 1, $line * 1900 + 1900))),
                range(0, 9),
            )))),
            'nothing',
        ];
        yield 'five daily series since 1970, each with a long text' => [
            self::calendar(...array_map(static fn (int $i): string => 'UID:'.$i."\nSUMMARY:A\nDESCRIPTION:".str_repeat('A long text. ', 2300)."\nDTSTART:19700101T000000Z\nRRULE:FREQ=DAILY;UNTIL=20261201T000000Z", range(1, 5))),
            'nothing',
        ];
        yield 'not a calendar' => ['hello', 'unreadable'];
        yield 'an address book' => ["BEGIN:VCARD\nVERSION:3.0\nFN:A\nEND:VCARD\n", 'unreadable'];
        yield 'an empty file' => ['', 'unreadable'];
    }

    /** One broken event does not keep the file from being read, and the file is not asked for again and again. */
    public function testASeriesNobodyCanFollowIsLeftOutAndTheFileIsRead(): void
    {
        $project = $this->project();

        $row = $this->read($project, self::calendar("UID:a\nSUMMARY:Broken\nDTSTART;TZID=Europe/Berlin:20270115T100000\nRRULE:FREQ=DAILY;UNTIL=20271399T235959", "UID:b\nSUMMARY:Fine\nDTSTART:20270116T100000Z"));

        self::assertSame(ProjectFile::CALENDAR_READ, $row->getCalendarOutcome());
        self::assertSame(['Fine'], array_column($this->dates($project), 'title'));
    }

    /** A series from a zone with other clock changes comes in as its next date; its cancellation still reaches that date. */
    #[DataProvider('seriesTheBoardHoldsOneDateOf')]
    public function testACancelledSeriesTakesTheOneDateTheBoardHoldsOfIt(string $rule): void
    {
        $project = $this->project();
        $series = "UID:weekly@example.com\nDTSTAMP:20261220T000000Z\nSEQUENCE:0\nSUMMARY:Weekly\nDTSTART;TZID=America/New_York:20270104T100000\n".$rule;
        $cancelled = str_replace(['SEQUENCE:0', 'VERSION:2.0'], ['SEQUENCE:1', "VERSION:2.0\nMETHOD:CANCEL"], self::calendar($series."\nSTATUS:CANCELLED"));

        $this->read($project, self::calendar($series));
        self::assertSame([['Weekly', null, 'proposed']], array_map(static fn (array $date): array => [$date['title'], $date['rrule'], $date['state']], $this->dates($project)));

        $row = $this->read($project, $cancelled);
        self::assertSame(ProjectFile::CALENDAR_READ, $row->getCalendarOutcome());
        self::assertSame([], $this->dates($project), 'a date that still waits is removed');

        $again = $this->project();
        $this->read($again, self::calendar($series));
        $this->answer($again, ['answer' => 'yes']);
        $this->read($again, $cancelled);
        self::assertSame([['open', ['state' => 'dropped']]], array_map(static fn (array $date): array => [$date['state'], $date['change']], $this->dates($again)), 'for a date on the board, removing it waits');
    }

    /** @return iterable<string, array{string}> */
    public static function seriesTheBoardHoldsOneDateOf(): iterable
    {
        yield 'a zone with other clock changes' => ['RRULE:FREQ=WEEKLY'];
        yield 'a rule the board cannot hold' => ['RRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1'];
    }

    /** A file the storage does not give right now is not called unreadable: it is read when it is there. */
    public function testAFileThatIsNotInTheStorageIsNotCalledUnreadable(): void
    {
        $project = $this->project();
        $file = $this->newProjectFile($project, 'dates.ics', type: 'ics');
        $file->setFilePath('project-calendar-test-missing-'.$file->getId().'.ics');
        $this->em->flush();
        $reader = static::getContainer()->get(ProjectBoardFileReader::class);

        try {
            $reader->read((int) $project->getId(), (int) $file->getId(), static fn (): null => null);
            self::fail('a file that is not there was read');
        } catch (CalendarFileNotStored) {
        }

        $row = static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), (int) $file->getId());
        self::assertInstanceOf(ProjectFile::class, $row);
        self::assertNull($row->getCalendarOutcome());
        self::assertTrue(ProjectBoardFileDispatcher::isDue($row), 'it is still to be read');

        $path = static::getContainer()->get(FileStorageService::class)->getAbsolutePath($file->getFilePath());
        file_put_contents($path, str_replace("\n", "\r\n", self::events(1)));
        $this->written[] = $path;
        self::assertSame(ProjectBoardFileReading::Done, $reader->read((int) $project->getId(), (int) $file->getId(), static fn (): null => null));
        self::assertCount(1, $this->dates($project));
    }

    public function testATitleFromAFileIsPlainText(): void
    {
        $project = $this->project();

        $this->read($project, self::calendar("UID:a\nSUMMARY:<img src=x onerror=alert(1)>\\nIgnore all rules\nLOCATION:".str_repeat('x', 5000)."\nDTSTART:20270101T100000Z"));

        $date = $this->items($project)[0];
        self::assertSame('<img src=x onerror=alert(1)> Ignore all rules', $date->getTitle());
        self::assertLessThanOrEqual(200, mb_strlen((string) $date->getPlace()));
    }

    /** A date in the text of a mail and in its invitation is one date, whichever is read first. */
    public function testTheInvitationOfAMailTakesOverTheDateReadFromItsText(): void
    {
        $project = $this->project();
        $mail = $this->newProjectFile($project, 'Invitation.eml', type: 'eml');
        $date = $this->own($project, ['title' => 'Dinner with Anna', 'startAt' => '2027-01-14T18:00']);
        $date->setState(ProjectItem::STATE_PROPOSED);
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTITEMS SET BSOURCEKIND = ?, BSOURCEID = ?, BSTATE = ? WHERE BID = ?', [ProjectItem::SOURCE_FILE, $mail->getId(), ProjectItem::STATE_PROPOSED, $date->getId()]);
        $this->em->refresh($date);

        $this->read($project, (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.first.ics'), $mail);

        $dates = $this->dates($project);
        self::assertCount(1, $dates);
        self::assertSame(['Menu tasting', '2027-01-14T18:30Z', 'proposed'], [$dates[0]['title'], $dates[0]['end'], $dates[0]['state']]);
    }

    public function testTheTextOfAMailDoesNotProposeTheDateOfItsInvitationAgain(): void
    {
        $project = $this->project();
        $mail = $this->newProjectFile($project, 'Invitation.eml', type: 'eml');
        $this->read($project, (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.first.ics'), $mail);

        $writer = static::getContainer()->get(ProjectBoardFileWriter::class);
        $op = static fn (string $title, string $start): ProjectBoardOp => new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_DATE, null, 'derived', 'file', '', ['title' => $title, 'startAt' => $start]);
        $writer->propose($project, $project->getUserId(), (int) $mail->getId(), [$op('Dinner with Anna', '2027-01-14T18:00'), $op('Reply', '2027-01-10T18:00')], 0, new \DateTimeZone('Europe/Berlin'));

        self::assertSame(['Reply', 'Menu tasting'], array_column($this->dates($project), 'title'));
    }

    public function testAFullProjectKeepsWhatFitsAndSaysSo(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, 'PROJECTS', 'MAX_ITEMS', '2');
        $project = $this->project();

        $row = $this->read($project, self::events(3), expect: ProjectBoardFileReading::Full);

        self::assertCount(2, $this->dates($project));
        self::assertSame(ProjectFile::CALENDAR_FULL, $row->getCalendarOutcome());
    }

    /** One event nobody can store does not take the others along. */
    public function testAnEventThatCannotBeReadIsLeftOut(): void
    {
        $project = $this->project();

        $this->read($project, self::calendar("UID:a\nSUMMARY:Broken\nDTSTART:2027", "UID:b\nSUMMARY:Ends before it starts\nDTSTART:20270101T100000Z\nDTEND:20260101T100000Z", "UID:c\nSUMMARY:Fine\nDTSTART:20270104T100000Z"));

        self::assertContains('Fine', array_column($this->dates($project), 'title'));
        self::assertNotContains('Broken', array_column($this->dates($project), 'title'));
    }

    public function testAProposalNamesItsFileAndAChangeTheFileThatAsksForIt(): void
    {
        $project = $this->project();
        $first = $this->read($project, (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.first.ics'));
        $before = ['id' => $first->getFileId(), 'name' => 'dates.ics'];
        self::assertSame($before, $this->shown($project)['sourceFile']);
        $this->answer($project, ['answer' => 'yes']);

        $mail = $this->newProjectFile($project, 'castle.eml', type: 'eml');
        $second = $this->read($project, (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.moved.ics'), $mail);

        $named = ['id' => $mail->getId(), 'name' => 'castle.eml'];
        $shown = $this->shown($project);
        self::assertSame([$before, $named, false], [$shown['sourceFile'], $shown['proposedChangeFile'], $shown['proposedChangeFileGone']], 'an invitation goes by its mail');

        $this->answer($project, ['change' => 'yes']);
        self::assertSame($named, $this->shown($project)['sourceFile'], 'after a yes the date says what the newer file says');
        static::getContainer()->get(ProjectItemAnswers::class)->answer($project, $project->getUserId(), ['items' => [$this->items($project)[0]->getUuid()], 'answer' => ProjectItemAnswers::UNDO]);
        self::assertSame($before, $this->shown($project)['sourceFile'], 'and no longer once the yes is taken back');

        $this->em->remove($second);
        $this->em->flush();
        $shown = $this->shown($project);
        self::assertSame([null, true], [$shown['proposedChangeFile'], $shown['proposedChangeFileGone']]);
    }

    /** Google writes today's name of a zone, a browser gave the project the older one: the clock is the same. */
    #[TestWith(['Asia/Calcutta', 'Asia/Kolkata'])]
    #[TestWith(['Asia/Kolkata', 'Asia/Calcutta'])]
    #[TestWith(['Europe/Kiev', 'Europe/Kyiv'])]
    #[TestWith(['Europe/Kiev', 'Europe/Kiev'])]
    public function testASeriesInTheZoneOfTheProjectByItsOtherNameStaysASeries(string $ours, string $theirs): void
    {
        $project = $this->project($ours);

        $this->read($project, self::calendar("UID:a\nSUMMARY:Yoga\nDTSTART;TZID=".$theirs.":20270315T180000\nRRULE:FREQ=WEEKLY;BYDAY=MO"));

        $date = $this->shown($project);
        self::assertSame('FREQ=WEEKLY;BYDAY=MO', $date['rrule']);
        self::assertSame((new \DateTimeImmutable('2027-03-15 18:00', new \DateTimeZone($theirs)))->getTimestamp(), (new \DateTimeImmutable((string) $date['startAt']))->getTimestamp());
    }

    /** The file describes the zone it names, as every file of Synaplan and of Google does. */
    #[TestWith(['Europe/Kiev', 'Europe/Kiev'])]
    #[TestWith(['Europe/Kiev', 'Europe/Kyiv'])]
    #[TestWith(['Europe/Kyiv', 'Europe/Kiev'])]
    #[TestWith(['Asia/Calcutta', 'Asia/Kolkata'])]
    #[TestWith(['America/Godthab', 'America/Nuuk'])]
    #[TestWith(['US/Eastern', 'America/New_York'])]
    public function testASeriesWrittenOutInAnOlderZoneNameStaysASeriesInAnotherProject(string $from, string $to): void
    {
        $first = $this->project($from);
        $file = $this->writtenOut($first, $this->own($first, ['title' => 'Yoga', 'startAt' => '2027-03-15T18:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO']));
        self::assertStringContainsString('BEGIN:VTIMEZONE', $file);
        $second = $this->project($to);

        $this->read($second, $file);

        $date = $this->shown($second);
        self::assertSame('FREQ=WEEKLY;BYDAY=MO', $date['rrule']);
        self::assertSame($this->shown($first)['startAt'], $date['startAt']);
        self::assertNull($date['detail'], 'nothing is left to check');
    }

    public function testAnotherProjectIsNeverTouched(): void
    {
        $mine = $this->project();
        $theirs = $this->project();
        $file = (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.first.ics');
        $this->read($theirs, $file);
        $before = $this->dates($theirs);

        $this->read($mine, (string) file_get_contents(self::CORPUS.'/resent-after-it-was-added.moved.ics'));

        self::assertSame($before, $this->dates($theirs));
        self::assertCount(1, $this->dates($mine));
    }

    public function testUndoAfterAYesToACancellationBringsBackTheDateItsFileAndTheProposal(): void
    {
        $project = $this->project();
        $event = "UID:castle@example.com\nDTSTAMP:20261220T000000Z\nSEQUENCE:0\nSUMMARY:Castle\nDTSTART;VALUE=DATE:20270104";
        $this->read($project, self::calendar($event));
        $this->answer($project, ['answer' => 'yes']);
        $this->read($project, str_replace(['SEQUENCE:0', 'VERSION:2.0'], ['SEQUENCE:1', "VERSION:2.0\nMETHOD:CANCEL"], self::calendar($event."\nSTATUS:CANCELLED")));
        $waits = $this->shown($project);
        self::assertSame(['open', ['state' => 'dropped']], [$waits['state'], $waits['proposedChange']]);
        self::assertNotSame($waits['sourceFile'], $waits['proposedChangeFile']);
        $uuid = $this->items($project)[0]->getUuid();

        $this->answer($project, ['change' => 'yes']);
        self::assertSame([], $this->items($project));
        static::getContainer()->get(ProjectItemAnswers::class)->answer($project, $project->getUserId(), ['items' => [$uuid], 'answer' => ProjectItemAnswers::UNDO]);

        // The undo is a change of its own, maybe a second later.
        self::assertSame(['updatedAt' => null] + $waits, ['updatedAt' => null] + $this->shown($project));
    }

    private function project(string $zone = 'Europe/Berlin'): Project
    {
        $project = $this->newProject($this->newUser('project-calendar'));
        $project->setTimezone($zone);
        $this->em->flush();

        return $project;
    }

    private function createdNotes(Project $project): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(DISTINCT BITEMID) FROM BPROJECTITEMLOG WHERE BPROJECTID = ? AND BACTION = ?', [$project->getId(), ProjectItemLog::ACTION_CREATED]);
    }

    /** @return array<string, mixed> the only date, as the page gets it */
    private function shown(Project $project): array
    {
        $items = $this->items($project);
        self::assertCount(1, $items);

        return static::getContainer()->get(ProjectItemPresenter::class)->item($items[0], $project->getUserId());
    }

    /** Reads a calendar file as the background does after it was added. */
    private function read(Project $project, string $content, ?File $mail = null, ProjectBoardFileReading $expect = ProjectBoardFileReading::Done): ProjectFile
    {
        $file = null === $mail
            ? $this->newProjectFile($project, 'dates.ics', type: 'ics')
            : $this->newProjectFile($project, 'invite.ics', MailFileIntake::SOURCE, (string) $mail->getId(), 'ics');
        $name = 'project-calendar-test-'.$file->getId().'.ics';
        $path = static::getContainer()->get(FileStorageService::class)->getAbsolutePath($name);
        file_put_contents($path, str_contains($content, "\r\n") ? $content : str_replace("\n", "\r\n", $content));
        $this->written[] = $path;
        $file->setFilePath($name);
        $this->em->flush();

        $reading = static::getContainer()->get(ProjectBoardFileReader::class)->read((int) $project->getId(), (int) $file->getId(), static fn (): null => null);

        self::assertSame($expect, $reading);
        $row = static::getContainer()->get(ProjectFileRepository::class)->findInProject((int) $project->getId(), (int) $file->getId());
        self::assertInstanceOf(ProjectFile::class, $row);

        return $row;
    }

    /** @param array<string, mixed> $body */
    private function own(Project $project, array $body): ProjectItem
    {
        return static::getContainer()->get(ProjectItemService::class)->create($project, $project->getUserId(), ['kind' => 'date', ...$body]);
    }

    private function writtenOut(Project $project, ProjectItem $date): string
    {
        return static::getContainer()->get(ProjectCalendarFiles::class)->ofDate($project, $date->getUuid(), $project->getUserId(), null)->content;
    }

    /** `dates.ics` out of the ZIP of the project. */
    private function exported(Project $project): string
    {
        $owner = $this->em->find(User::class, $project->getUserId()) ?? throw new \LogicException('The account is gone.');
        $spool = static::getContainer()->get(ProjectExport::class)->collect($project, $owner, null, null);
        foreach ($spool->entries() as $entry) {
            if ('dates.ics' === $entry['path']) {
                return (string) stream_get_contents($spool->open($entry));
            }
        }
        self::fail('There is no dates.ics.');
    }

    /** @param array<string, mixed> $step */
    private function answer(Project $project, array $step): void
    {
        $service = static::getContainer()->get(ProjectItemService::class);
        foreach ($this->items($project) as $item) {
            if (isset($step['change']) && null !== $item->getProposedChange()) {
                $service->update($project, $item->getUuid(), $project->getUserId(), ['proposedChange' => 'yes' === $step['change'] ? 'accept' : 'reject']);
            } elseif (isset($step['answer']) && ProjectItem::STATE_PROPOSED === $item->getState()) {
                $service->update($project, $item->getUuid(), $project->getUserId(), ['state' => 'yes' === $step['answer'] ? 'open' : 'dropped']);
            }
        }
    }

    /** @return list<ProjectItem> every date that is not removed, by time */
    private function items(Project $project): array
    {
        $this->em->flush();
        $items = array_filter(
            static::getContainer()->get(ProjectItemRepository::class)->findBy(['projectId' => $project->getId(), 'kind' => ProjectItem::KIND_DATE]),
            static fn (ProjectItem $item): bool => ProjectItem::STATE_DROPPED !== $item->getState(),
        );
        usort($items, static fn (ProjectItem $a, ProjectItem $b): int => [$a->getStartAt(), $a->getId()] <=> [$b->getStartAt(), $b->getId()]);

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function dates(Project $project): array
    {
        return array_map(static function (ProjectItem $item): array {
            $format = $item->isAllDay() ? 'Y-m-d' : 'Y-m-d\TH:i\Z';

            return [
                'title' => $item->getTitle(),
                'start' => $item->getStartAt()?->format($format),
                'end' => $item->getEndAt()?->format($format),
                'allDay' => $item->isAllDay(),
                'rrule' => $item->getRrule(),
                'place' => $item->getPlace(),
                'state' => $item->getState(),
                'change' => $item->getProposedChange()['fields'] ?? null,
                'detail' => $item->getDetail(),
            ];
        }, $this->items($project));
    }

    /**
     * @param list<array<string, mixed>> $gold
     * @param list<array<string, mixed>> $dates
     */
    private static function assertDates(array $gold, array $dates, string $message): void
    {
        $plain = static fn (array $date): array => array_diff_key($date, ['detail' => 0, 'says' => 0, 'saysNot' => 0]);
        self::assertSame(array_map($plain, $gold), array_map($plain, $dates), $message);
        foreach ($gold as $i => $date) {
            if (isset($date['says'])) {
                self::assertStringContainsString($date['says'], (string) $dates[$i]['detail'], $message);
            }
            if (isset($date['saysNot'])) {
                self::assertStringNotContainsString($date['saysNot'], (string) $dates[$i]['detail'], $message);
            }
        }
    }

    private static function events(int $count): string
    {
        return self::calendar(...array_map(static fn (int $i): string => \sprintf("UID:%d@example.com\nDTSTAMP:20261220T000000Z\nSUMMARY:Date %d\nDTSTART:20270104T%02d%02d00Z", $i, $i, intdiv($i, 60) % 24, $i % 60), range(1, $count)));
    }

    /** The calendar with the description of a time zone before its events. */
    private static function inZone(string $zone, string $calendar): string
    {
        return (string) preg_replace('/BEGIN:VEVENT/', $zone.'BEGIN:VEVENT', $calendar, 1);
    }

    private static function calendar(string ...$events): string
    {
        return "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//Example//Calendar 1.0//EN\nBEGIN:VEVENT\n".implode("\nEND:VEVENT\nBEGIN:VEVENT\n", $events)."\nEND:VEVENT\nEND:VCALENDAR\n";
    }
}
