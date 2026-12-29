<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectFile;
use App\Entity\ProjectItem;
use App\Entity\ProjectMemberFeed;
use App\Entity\User;
use App\Service\Project\Calendar\ProjectCalendarFeed;
use App\Service\Project\Calendar\ProjectFeedSource;
use App\Service\Project\Item\ProjectItemAnswers;
use App\Service\Project\Item\ProjectItemPresenter;
use App\Service\Project\Item\ProjectItemService;
use App\Tests\Trait\ProjectCalendarFilesTrait;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * A calendar file cannot prove who sent it (`03` §21, §0 #225). One with the
 * UID of a date and a very high version may ask for a change, but only a yes
 * makes that the version of the date: what the organizer sends later counts.
 */
final class ProjectCalendarForgedFileTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ProjectCalendarFilesTrait;
    use ProjectFixturesTrait;

    private const NOW = '2026-12-28 12:00:00';
    private const ANNA = 'ORGANIZER;CN=Anna:mailto:anna@example.org';
    private const EVE = 'ORGANIZER;CN=Anna:mailto:eve@example.net';
    private const FORGED = 999999;

    private EntityManagerInterface $em;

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

    public function testAfterANoTheOrganizersNextVersionIsAskedAndTheForgedOneIsNot(): void
    {
        $project = $this->confirmed();
        $forged = self::event(self::FORGED, 20);
        $this->read($project, $forged);
        self::assertSame(20, $this->asked($project));
        $this->answer($project, ['change' => 'no']);

        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, $forged)->getCalendarOutcome());
        self::assertNull($this->asked($project), 'a refused version is not asked again');

        self::assertSame(ProjectFile::CALENDAR_READ, $this->read($project, self::event(3, 15))->getCalendarOutcome());
        self::assertSame(15, $this->asked($project));
        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, $forged)->getCalendarOutcome());
        self::assertSame(15, $this->asked($project), 'nor while another one waits');

        $this->answer($project, ['change' => 'yes']);
        self::assertSame(15, $this->day($project));
        $this->read($project, $forged);
        self::assertNull($this->asked($project), 'nor after the yes to that one');
    }

    /** A forged question pushes no honest one away, whichever file is read first. */
    #[TestWith([[self::FORGED => 20, 3 => 15]])]
    #[TestWith([[3 => 15, self::FORGED => 20]])]
    public function testAfterANoToTheForgedQuestionTheOrganizersIsAsked(array $files): void
    {
        $project = $this->confirmed();
        foreach ($files as $version => $day) {
            self::assertSame(ProjectFile::CALENDAR_READ, $this->read($project, self::event($version, $day))->getCalendarOutcome());
        }
        self::assertSame(20, $this->asked($project));

        $this->together($project, ProjectItemAnswers::REJECT);
        self::assertSame([14, 15], [$this->day($project), $this->asked($project)]);

        $this->together($project, ProjectItemAnswers::ACCEPT);
        self::assertSame([15, null], [$this->day($project), $this->asked($project)]);
        self::assertStringStartsWith('000000003-', (string) $this->date($project)->getSourceVersion());
    }

    public function testManyForgedQuestionsDoNotLoseTheOrganizers(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(3, 15));
        foreach ([21, 22, 23] as $i => $day) {
            $this->read($project, self::event(self::FORGED - $i, $day));
        }

        $asked = [];
        while (null !== $day = $this->asked($project)) {
            $asked[] = $day;
            $this->answer($project, ['change' => 'no']);
        }

        self::assertSame([21, 22, 23, 15], $asked);
    }

    /** Two honest updates in the wrong order: the later one is asked, and one yes is enough. */
    public function testTwoUpdatesInTheWrongOrderAskForTheLaterOne(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(4, 16));
        $this->read($project, self::event(3, 15));
        self::assertSame(16, $this->asked($project));

        $this->answer($project, ['change' => 'yes']);

        self::assertSame([16, null], [$this->day($project), $this->asked($project)]);
        self::assertSame('older', $this->read($project, self::event(3, 15))->getCalendarOutcome());
    }

    public function testAnAnswerThatIsTakenBackPutsTheQuestionsBehindItBackToo(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(3, 15));
        $this->read($project, self::event(self::FORGED, 20));
        $before = $this->date($project)->getProposedChange();

        foreach ([ProjectItemAnswers::REJECT, ProjectItemAnswers::ACCEPT] as $answer) {
            $this->together($project, $answer);
            $this->together($project, ProjectItemAnswers::UNDO);
            self::assertEquals($before, $this->date($project)->getProposedChange());
            self::assertSame(14, $this->day($project));
        }
        $this->together($project, ProjectItemAnswers::REJECT);
        self::assertSame(15, $this->asked($project));
    }

    /** A file that came in between is not lost by an undo: the answer is no longer the last thing that happened. */
    public function testAnAnswerIsNotTakenBackOverAFileThatCameSince(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(4, 16));
        $this->read($project, self::event(self::FORGED, 20));
        $this->together($project, ProjectItemAnswers::REJECT);
        $this->read($project, self::event(3, 15));

        $undone = static::getContainer()->get(ProjectItemAnswers::class)->answer($project, $project->getUserId(), ['items' => [$this->date($project)->getUuid()], 'answer' => ProjectItemAnswers::UNDO]);

        self::assertSame(1, $undone['kept']);
        self::assertSame(16, $this->asked($project));
        $this->answer($project, ['change' => 'no']);
        self::assertSame(15, $this->asked($project));
    }

    /**
     * Every state of a date against every version and organizer (`03` §21).
     * The date stands at 14 January and version 2, the question at the 16th
     * and version 5, the file that is read at the 20th.
     *
     * @param array<int, array{string, int|null, int|null}> $expected by version: the outcome, the day of the date, the day asked for
     */
    #[TestWith(['none', [1 => ['read', 20, null], 2 => ['read', 20, null], 3 => ['read', 20, null], 5 => ['read', 20, null], self::FORGED => ['read', 20, null]]])]
    #[TestWith(['proposed', [1 => ['older', 14, null], 2 => ['nothing', 14, null], 3 => ['read', 20, null], 5 => ['read', 20, null], self::FORGED => ['read', 20, null]]])]
    #[TestWith(['held', [1 => ['older', 14, null], 2 => ['nothing', 14, null], 3 => ['read', 14, 20], 5 => ['read', 14, 20], self::FORGED => ['read', 14, 20]]])]
    #[TestWith(['asked', [1 => ['older', 14, 16], 2 => ['nothing', 14, 16], 3 => ['read', 14, 16], 5 => ['nothing', 14, 16], self::FORGED => ['read', 14, 20]]])]
    #[TestWith(['refused', [1 => ['older', 14, null], 2 => ['nothing', 14, null], 3 => ['read', 14, 20], 5 => ['nothing', 14, null], self::FORGED => ['read', 14, 20]]])]
    #[TestWith(['turnedDown', [1 => ['read', 20, null], 2 => ['nothing', null, null], 3 => ['read', 20, null], 5 => ['read', 20, null], self::FORGED => ['read', 20, null]]])]
    #[TestWith(['cancelled', [1 => ['nothing', null, null], 2 => ['nothing', null, null], 3 => ['read', 20, null], 5 => ['read', 20, null], self::FORGED => ['read', 20, null]]])]
    #[TestWith(['removed', [1 => ['nothing', null, null], 2 => ['nothing', null, null], 3 => ['read', 20, null], 5 => ['read', 20, null], self::FORGED => ['read', 20, null]]])]
    public function testEveryStateAgainstEveryVersionAndOrganizer(string $state, array $expected): void
    {
        foreach ($expected as $version => $result) {
            foreach ([self::ANNA, '', self::EVE] as $organizer) {
                $project = $this->inState($state);
                $before = array_map(static fn (ProjectItem $item): array => [$item->getUuid(), $item->getStartAt()?->format('c'), $item->getProposedChange()], $this->items($project));

                $outcome = $this->read($project, self::event($version, 20, $organizer))->getCalendarOutcome();

                $cell = \sprintf('%s, version %d, %s', $state, $version, $organizer ?: 'nobody');
                $items = $this->items($project);
                if (self::EVE === $organizer) {
                    // Another event: always a proposal of its own beside a date that nothing happened to.
                    $own = array_pop($items);
                    self::assertSame(['read', 'proposed', '20'], [$outcome, $own?->getState(), $own?->getStartAt()?->format('j')], $cell);
                    self::assertSame($before, array_map(static fn (ProjectItem $item): array => [$item->getUuid(), $item->getStartAt()?->format('c'), $item->getProposedChange()], $items), $cell);
                    continue;
                }
                self::assertLessThanOrEqual(1, \count($items), $cell);
                self::assertSame($result, [$outcome, [] === $items ? null : $this->day($project), [] === $items ? null : $this->asked($project)], $cell);
            }
        }
    }

    private function inState(string $state): Project
    {
        if ('none' === $state) {
            return $this->project();
        }
        if (\in_array($state, ['proposed', 'turnedDown', 'cancelled'], true)) {
            $project = $this->project();
            $this->read($project, self::event(2, 14));
            if ('turnedDown' === $state) {
                $this->answer($project, ['answer' => 'no']);
            } elseif ('cancelled' === $state) {
                $this->read($project, self::event(4, 14, more: 'STATUS:CANCELLED'));
            }

            return $project;
        }
        $project = $this->confirmed();
        if ('removed' === $state) {
            $this->update($project, ['state' => 'dropped']);
        } elseif ('held' !== $state) {
            $this->read($project, self::event(5, 16));
            if ('refused' === $state) {
                $this->answer($project, ['change' => 'no']);
            }
        }

        return $project;
    }

    public function testAfterAYesTheDateHoldsTheHighVersionAndAnOlderFileSaysSo(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(self::FORGED, 20));
        $this->answer($project, ['change' => 'yes']);
        self::assertSame(20, $this->day($project));
        self::assertStringStartsWith('000999999-', (string) $this->date($project)->getSourceVersion());

        self::assertSame('older', $this->read($project, self::event(3, 15))->getCalendarOutcome());

        self::assertSame([20, null], [$this->day($project), $this->asked($project)]);
    }

    public function testAFileThatIsOlderButSaysTheSameHasNothingNew(): void
    {
        $project = $this->confirmed();

        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, self::event(1, 14))->getCalendarOutcome());
        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, self::event(2, 14))->getCalendarOutcome());
        self::assertSame('older', $this->read($project, self::event(1, 14, more: 'STATUS:CANCELLED'))->getCalendarOutcome());
    }

    /** The person changed the date by hand: its own file is not older than it, only not new. */
    public function testTheFileOfADateThatWasChangedByHandIsNotCalledOlder(): void
    {
        $project = $this->confirmed();
        $this->update($project, ['title' => 'Dinner']);

        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, self::event(2, 14))->getCalendarOutcome());
        self::assertSame('Dinner', $this->date($project)->getTitle());
    }

    public function testAForgedCancellationThatWasRefusedHoldsNothingBack(): void
    {
        $project = $this->confirmed();
        $forged = self::event(self::FORGED, 14, more: 'STATUS:CANCELLED');
        $this->read($project, $forged);
        self::assertSame(['state' => 'dropped'], $this->date($project)->getProposedChange()['fields'] ?? null);
        $this->answer($project, ['change' => 'no']);

        $this->read($project, $forged);
        self::assertNull($this->date($project)->getProposedChange());

        $this->read($project, self::event(3, 15));
        self::assertSame(15, $this->asked($project));
    }

    public function testAfterAYesToACancellationAnOlderVersionBringsTheDateNotBack(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(self::FORGED, 14, more: 'STATUS:CANCELLED'));
        $this->answer($project, ['change' => 'yes']);

        // The date is off the board, so its line does not speak of it.
        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, self::event(3, 15))->getCalendarOutcome());

        self::assertSame([], $this->items($project));
    }

    public function testAProposalThatTookAForgedVersionAndWasTurnedDownComesBackWithTheOrganizersNext(): void
    {
        $project = $this->project();
        $this->read($project, self::event(2, 14));
        $forged = self::event(self::FORGED, 20);
        $this->read($project, $forged);
        self::assertSame(20, $this->day($project));
        $this->answer($project, ['answer' => 'no']);

        $this->read($project, $forged);
        self::assertSame([], $this->items($project));

        $this->read($project, self::event(3, 15));
        self::assertSame([15, 'proposed'], [$this->day($project), $this->date($project)->getState()]);
        $this->read($project, $forged);
        self::assertSame(15, $this->day($project), 'the refused one stays refused');
    }

    /** Also when the forged file was there before the real invitation. */
    public function testAForgedFirstVersionThatWasTurnedDownHoldsNothingBack(): void
    {
        $project = $this->project();
        $this->read($project, self::event(self::FORGED, 20));
        $this->answer($project, ['answer' => 'no']);

        $this->read($project, self::event(0, 14));

        self::assertSame(14, $this->day($project));
    }

    public function testAProposalThatTookAForgedVersionAndWasAddedHoldsIt(): void
    {
        $project = $this->project();
        $this->read($project, self::event(2, 14));
        $this->read($project, self::event(self::FORGED, 20));
        self::assertSame('older', $this->read($project, self::event(3, 15))->getCalendarOutcome());
        $this->answer($project, ['answer' => 'yes']);

        self::assertSame('older', $this->read($project, self::event(3, 15))->getCalendarOutcome());

        self::assertSame([20, null], [$this->day($project), $this->asked($project)]);
    }

    /** Nobody is asked about a proposal that is cancelled, so its cancellation is no version it holds. */
    public function testAProposalAForgedCancellationTookAwayComesBackWithTheOrganizersNext(): void
    {
        $project = $this->project();
        $this->read($project, self::event(2, 14));
        $this->read($project, self::event(self::FORGED, 14, more: 'STATUS:CANCELLED'));
        self::assertSame([], $this->items($project));

        $this->read($project, self::event(2, 14));
        self::assertSame([], $this->items($project), 'what was cancelled does not come back by itself');

        $this->read($project, self::event(3, 15));
        self::assertSame(15, $this->day($project));
    }

    /** The third way to set the bar: a file that asks nothing because it says what the date says. */
    public function testAForgedFileThatSaysTheSameHoldsNothingBack(): void
    {
        foreach ([true, false] as $yes) {
            $project = $this->project();
            $this->read($project, self::event(2, 14));
            if ($yes) {
                $this->answer($project, ['answer' => 'yes']);
            }
            $source = $this->date($project)->getSourceId();
            self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, self::event(self::FORGED, 14))->getCalendarOutcome());
            self::assertSame($source, $this->date($project)->getSourceId(), 'nor does the date go by it');

            $this->read($project, self::event(3, 15));

            self::assertSame(15, $yes ? $this->asked($project) : $this->day($project));
        }
    }

    /** An open question is answered by a later version that takes it back, not by an earlier one. */
    public function testOnlyALaterVersionThatSaysWhatTheDateSaysTakesTheQuestionAway(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(4, 15));

        $this->read($project, self::event(3, 14));
        self::assertSame(15, $this->asked($project));

        $this->read($project, self::event(5, 14));
        self::assertNull($this->asked($project));
    }

    /** The same question in a file with a higher version: a yes takes the version that was asked. */
    public function testAForgedFileDoesNotRaiseTheVersionOfTheQuestionThatWaits(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(3, 15));
        $this->read($project, self::event(self::FORGED, 15));
        $this->answer($project, ['change' => 'yes']);

        $this->read($project, self::event(4, 16));

        self::assertSame(16, $this->asked($project));
    }

    /** The other way round: the organizer asks what the forged file asked, and a yes must not hold the forged version. */
    public function testTheOrganizersVersionLowersTheOneOfAQuestionThatSaysTheSame(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(self::FORGED, 15));
        $honest = $this->read($project, self::event(3, 15));

        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $honest->getCalendarOutcome());
        self::assertSame(15, $this->asked($project));
        $this->answer($project, ['change' => 'yes']);
        self::assertStringStartsWith('000000003-', (string) $this->date($project)->getSourceVersion());

        $this->read($project, self::event(4, 16));
        self::assertSame(16, $this->asked($project));
    }

    public function testAYesThatIsTakenBackPutsTheVersionAndTheOrganizerBack(): void
    {
        $project = $this->confirmed('');
        $before = $this->known($project);
        self::assertNull($before['organizer']);
        $this->read($project, self::event(self::FORGED, 20));
        self::assertSame($before, $this->known($project), 'a question sets nothing');

        $this->together($project, ProjectItemAnswers::ACCEPT);
        self::assertSame(hash('sha256', 'anna@example.org'), $this->known($project)['organizer']);
        $this->together($project, ProjectItemAnswers::UNDO);
        self::assertSame($before, $this->known($project));
        self::assertSame(20, $this->asked($project));

        // The question that is back carries its version as before.
        $this->together($project, ProjectItemAnswers::REJECT);
        $this->read($project, self::event(self::FORGED, 20));
        self::assertNull($this->asked($project));
        $this->read($project, self::event(3, 15));
        self::assertSame(15, $this->asked($project));
    }

    public function testANoThatIsTakenBackPutsEverythingBack(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(self::FORGED, 20));
        $before = $this->known($project);
        $this->together($project, ProjectItemAnswers::REJECT);
        self::assertNotSame($before, $this->known($project));

        $this->together($project, ProjectItemAnswers::UNDO);

        self::assertSame($before, $this->known($project));
        self::assertSame(20, $this->asked($project));
    }

    #[TestWith([ProjectItemAnswers::ACCEPT])]
    #[TestWith([ProjectItemAnswers::REJECT])]
    public function testAnAnswerToAProposalThatIsTakenBackPutsItsVersionBack(string $answer): void
    {
        $project = $this->project();
        $this->read($project, self::event(2, 14));
        $before = $this->known($project);
        $item = $this->date($project)->getUuid();
        $answers = static::getContainer()->get(ProjectItemAnswers::class);

        $answers->answer($project, $project->getUserId(), ['items' => [$item], 'answer' => $answer]);
        $answers->answer($project, $project->getUserId(), ['items' => [$item], 'answer' => ProjectItemAnswers::UNDO]);

        self::assertSame($before, $this->known($project));
        self::assertSame('older', $this->read($project, self::event(1, 13))->getCalendarOutcome());
    }

    public function testAnEventOfAnotherOrganizerIsADateOfItsOwn(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(3, 15));
        $before = $this->known($project) + ['asked' => $this->date($project)->getProposedChange(), 'updated' => $this->date($project)->getUpdated()->format('c')];

        $this->read($project, self::event(self::FORGED, 20, self::EVE));

        $items = $this->items($project);
        self::assertCount(2, $items);
        self::assertSame(['proposed', 20], [$items[1]->getState(), (int) $items[1]->getStartAt()?->format('j')]);
        self::assertSame($before, $this->known($project) + ['asked' => $items[0]->getProposedChange(), 'updated' => $items[0]->getUpdated()->format('c')]);

        // Each organizer goes on with their own.
        $this->read($project, self::event(self::FORGED + 1, 21, self::EVE));
        $this->read($project, self::event(4, 16));
        self::assertSame([16, 21], [$this->asked($project), (int) $this->items($project)[1]->getStartAt()?->format('j')]);
        self::assertCount(2, $this->items($project));
    }

    public function testACancellationOfAnotherOrganizerDoesNothing(): void
    {
        $project = $this->confirmed();
        $before = $this->known($project);

        $row = $this->read($project, self::event(self::FORGED, 14, self::EVE, 'STATUS:CANCELLED'));

        self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $row->getCalendarOutcome());
        self::assertSame([$before, null], [$this->known($project), $this->asked($project)]);
        self::assertCount(1, $this->items($project));
    }

    /** The single date of a series is known by its original start beside the UID, and by the organizer. */
    public function testTheMovedDayOfASeriesOfAnotherOrganizerLeavesTheDayOfTheBoardAlone(): void
    {
        $project = $this->project();
        $day = static fn (int $sequence, int $hour, string $organizer): string => self::calendar("UID:series@example.org\nDTSTAMP:20261220T000000Z\nSEQUENCE:{$sequence}\n{$organizer}\nSUMMARY:Rehearsal\nRECURRENCE-ID:20270105T100000Z\nDTSTART:20270105T{$hour}0000Z");
        $this->read($project, $day(1, 11, self::ANNA));
        $this->answer($project, ['answer' => 'yes']);

        $this->read($project, $day(self::FORGED, 15, self::EVE));
        self::assertCount(2, $this->items($project));
        self::assertNull($this->items($project)[0]->getProposedChange());

        $this->read($project, $day(2, 12, self::ANNA));
        $items = $this->items($project);
        self::assertCount(2, $items);
        self::assertStringContainsString('12:00', (string) ($items[0]->getProposedChange()['fields']['startAt'] ?? ''));
    }

    /** One organizer, written as calendar programs write it, or not named at all. */
    #[TestWith(['ORGANIZER:MAILTO:Anna@Example.org', 'ORGANIZER:mailto:anna@example.org'])]
    #[TestWith(['ORGANIZER;CN="Anna, the host":mailto: anna@example.org ', 'ORGANIZER:mailto:anna@example.org'])]
    #[TestWith(['ORGANIZER;CN=Anna;EMAIL=Anna@example.org:/aMTIz/principal/', 'ORGANIZER:mailto:anna@example.org'])]
    #[TestWith(['', 'ORGANIZER:mailto:anna@example.org'])]
    #[TestWith(['ORGANIZER:mailto:anna@example.org', ''])]
    #[TestWith(['ORGANIZER:mailto:anna@example.org', 'ORGANIZER:mailto:'])]
    #[TestWith(['ORGANIZER:mailto:anna@example.org', 'ORGANIZER;CN=Unknown Organizer:mailto:unknownorganizer@calendar.google.com'])]
    #[TestWith(['ORGANIZER:invalid:nomail', 'ORGANIZER:mailto:anna@example.org'])]
    #[TestWith(['ORGANIZER:/principals/anna', 'ORGANIZER:/Principals/anna'])]
    public function testTheSameOrganizerIsRecognised(string $first, string $second): void
    {
        $project = $this->confirmed($first);

        $this->read($project, self::event(3, 15, $second));

        self::assertCount(1, $this->items($project));
        self::assertSame(15, $this->asked($project));
    }

    /** From all three ways out: the file of one date, the subscription and the export. */
    public function testWhatTheProjectWroteMeetsItsDateWhoeverOrganizedIt(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(3, 15));
        $this->own($project, ['title' => 'Yoga', 'startAt' => '2027-03-15T18:00', 'rrule' => 'FREQ=WEEKLY;COUNT=5']);
        $before = array_map(static fn (ProjectItem $item): array => [$item->getUuid(), $item->getStartAt()?->format('c'), $item->getProposedChange(), $item->getSourceVersion()], $this->items($project));
        self::assertCount(2, $before);

        foreach ([$this->writtenOut($project, $this->date($project)), $this->exported($project), $this->feed($project)[1]] as $file) {
            self::assertStringNotContainsString('ORGANIZER', $file);
            // A calendar program may name its own user on the way.
            foreach ([$file, str_replace("BEGIN:VEVENT\r\n", "BEGIN:VEVENT\r\n".self::EVE."\r\n", $file)] as $back) {
                self::assertSame(ProjectFile::CALENDAR_NOTHING_NEW, $this->read($project, $back)->getCalendarOutcome());
                self::assertSame($before, array_map(static fn (ProjectItem $item): array => [$item->getUuid(), $item->getStartAt()?->format('c'), $item->getProposedChange(), $item->getSourceVersion()], $this->items($project)));
            }
        }
    }

    /** A date the project wrote out and that comes back changed is asked once, and a no holds. */
    public function testAForgedFileWithTheDatesOwnIdHoldsNothingBack(): void
    {
        $project = $this->project();
        $date = $this->own($project, ['title' => 'Menu tasting', 'startAt' => '2027-01-14T18:00']);
        $forged = static fn (int $sequence, int $day): string => self::event($sequence, $day, '', uid: $date->getUuid());
        $this->read($project, $forged(self::FORGED, 20));
        self::assertSame(20, $this->asked($project));
        $this->answer($project, ['change' => 'no']);

        $this->read($project, $forged(self::FORGED, 20));
        self::assertNull($this->asked($project));
        $this->read($project, $forged(1, 15));
        self::assertSame(15, $this->asked($project));
    }

    /** The date came with an invitation and is written out under its own id: two events, one date. */
    public function testAYesToTheFileUnderTheDatesOwnIdLeavesTheVersionOfTheInvitationAlone(): void
    {
        $project = $this->confirmed();
        $version = $this->date($project)->getSourceVersion();
        $this->read($project, self::event(self::FORGED, 20, self::EVE, uid: $this->date($project)->getUuid()));
        self::assertSame(20, $this->asked($project));
        $this->answer($project, ['change' => 'yes']);

        self::assertSame($version, $this->date($project)->getSourceVersion());
        $this->read($project, self::event(3, 15));
        self::assertSame(15, $this->asked($project));
    }

    public function testThreeVersionsInAnyOrderAreOneDateAtTheLastOne(): void
    {
        $project = $this->project();

        $outcomes = array_map(fn (int $version): ?string => $this->read($project, self::event($version, 13 + $version))->getCalendarOutcome(), [3, 1, 2]);

        self::assertSame([ProjectFile::CALENDAR_READ, 'older', 'older'], $outcomes);
        self::assertCount(1, $this->items($project));
        self::assertSame(16, $this->day($project));
        self::assertStringStartsWith('000000003-', (string) $this->date($project)->getSourceVersion());
    }

    /** Something came of the file, so it does not speak of what was left out. */
    public function testAFileWithAnOlderAndANewDateSaysItWasRead(): void
    {
        $project = $this->confirmed();
        $file = self::calendar(self::lines(1, 20), self::lines(1, 21, uid: 'other@example.org'));

        self::assertSame(ProjectFile::CALENDAR_READ, $this->read($project, $file)->getCalendarOutcome());
        self::assertSame('older', $this->read($project, $file)->getCalendarOutcome());
    }

    /** Closed by hand while a question waits: the person decided, and the file does not ask again. */
    public function testAQuestionThatAChangeByHandTookAwayIsNotAskedAgain(): void
    {
        $project = $this->confirmed();
        $this->read($project, self::event(self::FORGED, 20));
        $this->update($project, ['state' => 'done']);
        self::assertNull($this->asked($project));

        $this->read($project, self::event(self::FORGED, 20));
        self::assertNull($this->asked($project));
        $this->read($project, self::event(3, 15));
        self::assertSame(15, $this->asked($project));
    }

    /** A date the person removed by hand, and a forged file that finds it by its time and title. */
    public function testAForgedFileOnARemovedDateHoldsNothingBack(): void
    {
        $project = $this->project();
        $date = $this->own($project, ['title' => 'Menu tasting', 'startAt' => '2027-01-14T18:00']);
        $this->update($project, ['state' => 'dropped']);
        $this->read($project, self::event(self::FORGED, 14));
        $this->read($project, self::event(self::FORGED, 14));
        self::assertSame([], $this->items($project));

        $this->read($project, self::event(3, 15));

        self::assertSame([$date->getUuid(), 15], [$this->date($project)->getUuid(), $this->day($project)]);
    }

    /** A question from before the two columns, or from a server that still runs the older code: the version of the date is the one that was asked. */
    public function testAQuestionWithoutAVersionIsRefusedWithTheOneTheDateHolds(): void
    {
        $project = $this->confirmed();
        $asked = json_encode(['fields' => ['startAt' => '2027-01-20T17:00:00+00:00'], 'stage' => 0, 'messageId' => 0, 'fileId' => $this->date($project)->getSourceId()], \JSON_THROW_ON_ERROR);
        $this->em->getConnection()->executeStatement('UPDATE BPROJECTITEMS SET BPROPOSAL = ?, BSOURCEVERSION = ?, BSOURCEORGANIZER = NULL WHERE BPROJECTID = ?', [$asked, '000999999-20261220T000000', $project->getId()]);
        $this->em->refresh($this->date($project));
        $this->answer($project, ['change' => 'no']);

        $this->read($project, self::event(self::FORGED, 20));
        self::assertNull($this->asked($project));
        $this->read($project, self::event(3, 15));
        self::assertSame(15, $this->asked($project));
    }

    /** What the model suggests has no version, and a no to it says nothing about a file. */
    public function testANoToAChangeFromAChatLeavesTheVersionAlone(): void
    {
        $project = $this->confirmed();
        $before = $this->known($project);
        $this->date($project)->setProposedChange(['fields' => ['title' => 'Dinner'], 'stage' => 0, 'messageId' => 7]);

        $this->answer($project, ['change' => 'no']);

        self::assertSame($before, $this->known($project));
    }

    /** A calendar that asks whether something changed must hear so whenever the file did. */
    public function testNoAnswerChangesTheSubscriptionWithoutItsTag(): void
    {
        $project = $this->confirmed();
        $seen = [$this->feed($project)];
        foreach (['yes', 'no'] as $i => $answer) {
            $this->read($project, self::event(self::FORGED + $i, 20 + $i));
            $seen[] = $this->feed($project);
            $this->answer($project, ['change' => $answer]);
            $seen[] = $this->feed($project);
            $this->together($project, ProjectItemAnswers::UNDO);
            $seen[] = $this->feed($project);
        }

        foreach (array_slice($seen, 1) as $i => [$tag, $file]) {
            self::assertTrue($tag !== $seen[$i][0] || $file === $seen[$i][1], 'the file changed under its tag');
        }
        self::assertGreaterThan(1, \count(array_unique(array_column($seen, 1))));
    }

    public function testTheAddressOfTheOrganizerIsNowhere(): void
    {
        $project = $this->confirmed('');
        $this->read($project, self::event(3, 15));
        $shown = [$this->shown($project)];
        $this->together($project, ProjectItemAnswers::ACCEPT);
        $shown[] = $this->shown($project);
        $this->read($project, self::event(4, 16));
        $this->together($project, ProjectItemAnswers::REJECT);
        $this->read($project, self::event(5, 17, self::EVE));
        $this->read($project, self::event(6, 18));
        $this->read($project, self::event(7, 19));
        $shown[] = $this->shown($project);
        self::assertCount(1, $this->date($project)->getProposedChange()['behind'] ?? []);
        $connection = $this->em->getConnection();
        $stored = json_encode([
            $connection->fetchAllAssociative('SELECT * FROM BPROJECTITEMS WHERE BPROJECTID = ?', [$project->getId()]),
            $connection->fetchAllAssociative('SELECT * FROM BPROJECTITEMLOG WHERE BPROJECTID = ?', [$project->getId()]),
            $connection->fetchAllAssociative('SELECT * FROM BPROJECTFILES WHERE BPROJECTID = ?', [$project->getId()]),
        ], \JSON_THROW_ON_ERROR);

        self::assertStringContainsString(hash('sha256', 'anna@example.org'), $stored);
        foreach (['anna@', 'eve@', 'example.org', 'example.net', 'mailto'] as $part) {
            self::assertStringNotContainsStringIgnoringCase($part, $stored);
        }
        $shown = json_encode($shown, \JSON_THROW_ON_ERROR).$this->exportedJson($project).$this->feed($project)[1].$this->writtenOut($project, $this->date($project));
        self::assertStringNotContainsStringIgnoringCase('anna@', $shown);
        self::assertStringNotContainsString(hash('sha256', 'anna@example.org'), $shown, 'nor is the hash in an answer of the API');
    }

    private function project(): Project
    {
        $project = $this->newProject($this->newUser('project-calendar-forged'));
        $project->setTimezone('Europe/Berlin');
        $this->em->flush();

        return $project;
    }

    /** A project with the date of 14 January at version 2, added by its person. */
    private function confirmed(string $organizer = self::ANNA): Project
    {
        $project = $this->project();
        $this->read($project, self::event(2, 14, $organizer));
        $this->answer($project, ['answer' => 'yes']);
        self::assertSame(['open', 14], [$this->date($project)->getState(), $this->day($project)]);

        return $project;
    }

    private static function event(int $sequence, int $day, string $organizer = self::ANNA, string $more = '', string $uid = 'castle@calendar.test'): string
    {
        return self::calendar(self::lines($sequence, $day, $organizer, $more, $uid));
    }

    private static function lines(int $sequence, int $day, string $organizer = self::ANNA, string $more = '', string $uid = 'castle@calendar.test'): string
    {
        return implode("\n", array_filter(["UID:{$uid}", 'DTSTAMP:20261220T000000Z', "SEQUENCE:{$sequence}", $organizer, 'SUMMARY:Menu tasting', "DTSTART:202701{$day}T170000Z", $more]));
    }

    private function date(Project $project): ProjectItem
    {
        return $this->items($project)[0];
    }

    private function day(Project $project): int
    {
        return (int) $this->date($project)->getStartAt()?->format('j');
    }

    /** The day the date is asked to move to, or null when nothing waits. */
    private function asked(Project $project): ?int
    {
        $start = $this->date($project)->getProposedChange()['fields']['startAt'] ?? null;

        return null === $start ? null : (int) (new \DateTimeImmutable($start))->format('j');
    }

    /** @return array{version: string|null, organizer: string|null, refused: string|null} what the project knows of the event of its first date */
    private function known(Project $project): array
    {
        $date = $this->date($project);

        return ['version' => $date->getSourceVersion(), 'organizer' => $date->getSourceOrganizer(), 'refused' => $date->getSourceRefused()];
    }

    /** @param array<string, mixed> $body */
    private function update(Project $project, array $body): void
    {
        static::getContainer()->get(ProjectItemService::class)->update($project, $this->date($project)->getUuid(), $project->getUserId(), $body);
    }

    /** The answer the page gives with its buttons, which can be taken back. */
    private function together(Project $project, string $answer): void
    {
        $done = static::getContainer()->get(ProjectItemAnswers::class)->answer($project, $project->getUserId(), ['items' => [$this->date($project)->getUuid()], 'answer' => $answer]);

        self::assertCount(1, $done['items']);
    }

    /** @return array<string, mixed> */
    private function shown(Project $project): array
    {
        return static::getContainer()->get(ProjectItemPresenter::class)->item($this->date($project), $project->getUserId());
    }

    /** @return array{string, string} the tag and the file of the subscription */
    private function feed(Project $project): array
    {
        $this->em->flush();
        $feed = static::getContainer()->get(ProjectCalendarFeed::class);
        $zone = new \DateTimeZone('Europe/Berlin');
        $source = new ProjectFeedSource(new ProjectMemberFeed((int) $project->getId(), $project->getUserId(), str_repeat('x', 43), new \DateTimeImmutable(self::NOW)), $project, $zone, new \DateTimeImmutable('2026-10-01', $zone));

        return [$feed->etag($source), $feed->write($source)];
    }
}
