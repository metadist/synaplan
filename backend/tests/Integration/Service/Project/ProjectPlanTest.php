<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Board\ProjectBoardChanges;
use App\Service\Project\Board\ProjectBoardStage;
use App\Service\Project\Board\ProjectBoardUndo;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Board\ProjectPlanSuggestions;
use App\Service\Project\Board\ProjectPlanWriter;
use App\Service\Project\Item\ProjectItemChanger;
use App\Service\Project\Item\ProjectItemInput;
use App\Service\Project\Item\ProjectItemLimit;
use App\Service\Project\ProjectsConfig;
use App\Service\Project\Sharing\ProjectPrivacy;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A plan a chat run writes, against the real database: every step is on
 * the board at once, the answer names all of them, and one "Undo" takes
 * the plan back.
 */
final class ProjectPlanTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const QUESTION = 9001;
    private const ANSWER = 9002;
    private const RUN = 77;

    private EntityManagerInterface $em;
    private ProjectItemRepository $items;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->items = static::getContainer()->get(ProjectItemRepository::class);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testEveryStepIsOnTheBoardAtOnceInTheOrderOfThePlan(): void
    {
        [$owner, $project] = $this->kitchen();

        $written = $this->write($owner, $project, [
            ['kind' => 'task', 'title' => 'Measure the room'],
            ['kind' => 'task', 'title' => 'Get three offers', 'day' => '2027-01-15', 'detail' => 'Worktop and fronts.'],
            ['kind' => 'date', 'title' => 'Fitter comes', 'day' => '2027-02-01', 'time' => '09:30'],
            ['kind' => 'decision', 'title' => 'Done within three months'],
            ['kind' => 'cost', 'title' => 'Budget', 'amount' => 12000],
        ]);

        self::assertSame([], $written['skipped']);
        self::assertSame(['task', 'task', 'date', 'decision', 'cost'], array_column($written['changes'], 'kind'));
        self::assertSame([ProjectBoardWriter::ADDED], array_values(array_unique(array_column($written['changes'], 'action'))));

        $stored = $this->stored($project);
        self::assertSame(['open'], array_values(array_unique(array_map(static fn (ProjectItem $item): string => $item->getState(), $stored))));
        self::assertSame(['message'], array_values(array_unique(array_map(static fn (ProjectItem $item): string => $item->getSourceKind(), $stored))));
        self::assertSame([1, 2, 3, null, null], array_map(static fn (ProjectItem $item): ?int => $item->getSort(), $stored));

        $offers = $stored[1];
        self::assertSame(['2027-01-15', true, 'Worktop and fronts.'], [$offers->getEndAt()?->format('Y-m-d'), $offers->isAllDay(), $offers->getDetail()]);
        $fitter = $stored[2];
        // 09:30 in Berlin, stored in UTC.
        self::assertSame(['2027-02-01 08:30', false], [$fitter->getStartAt()?->format('Y-m-d H:i'), $fitter->isAllDay()]);
        self::assertSame(['12000.00', true], [$stored[4]->getAmount(), $stored[4]->isEstimated()]);

        $logs = static::getContainer()->get(ProjectItemLogRepository::class)->findBy(['projectId' => (int) $project->getId()]);
        self::assertCount(5, $logs);
        foreach ($logs as $log) {
            self::assertSame([ProjectItemLog::ACTION_CREATED, 1, self::ANSWER, self::RUN, $owner->getId()], [$log->getAction(), $log->getStage(), $log->getMessageId(), $log->getRunId(), $log->getByUserId()]);
        }
    }

    public function testTheAnswerNamesThePlanAndOneUndoTakesAllOfItBack(): void
    {
        [$owner, $project] = $this->kitchen();
        $userId = (int) $owner->getId();
        $this->write($owner, $project, [
            ['kind' => 'task', 'title' => 'Measure the room'],
            ['kind' => 'date', 'title' => 'Fitter comes', 'day' => '2027-02-01'],
        ]);

        $answers = static::getContainer()->get(ProjectBoardChanges::class)->ofAnswers($project, $userId, [self::ANSWER]);
        self::assertCount(1, $answers);
        self::assertSame([['added', true], ['added', true]], array_map(static fn (array $change): array => [$change['action'], $change['canUndo']], $answers[0]['changes']));

        self::assertSame(['restored' => 2, 'kept' => 0], static::getContainer()->get(ProjectBoardUndo::class)->ofAnswer($project, $userId, self::ANSWER));
        self::assertSame(['dropped', 'dropped'], array_map(static fn (ProjectItem $item): string => $item->getState(), $this->stored($project)));
    }

    public function testAStepThatDoesNotFitIsLeftOutAndNamedAndTheOthersAreWritten(): void
    {
        [$owner, $project] = $this->kitchen();

        $written = $this->write($owner, $project, [
            ['kind' => 'task', 'title' => 'Measure the room'],
            ['kind' => 'date', 'title' => 'Fitter comes'],
            ['kind' => 'task', 'title' => 'Order the tiles', 'day' => 'next Friday'],
            ['kind' => 'note', 'title' => 'A note'],
            ['kind' => 'task', 'title' => '  '],
            'not a step',
            ['kind' => 'cost', 'title' => 'Budget'],
            ['kind' => 'task', 'title' => 'Pay', 'parentId' => 5, 'state' => 'done', 'waiting' => true],
        ]);

        self::assertSame(['Measure the room', 'Pay'], array_map(static fn (ProjectItem $item): string => $item->getTitle(), $this->stored($project)));
        self::assertCount(6, $written['skipped']);
        self::assertStringContainsString('"Fitter comes": startAt is required', $written['skipped'][0]);
        self::assertStringContainsString('"Order the tiles": day must be YYYY-MM-DD', $written['skipped'][1]);
        self::assertStringContainsString('"A note": kind must be one of task, date, decision, cost', $written['skipped'][2]);
        $pay = $this->stored($project)[1];
        self::assertSame(['open', null, null], [$pay->getState(), $pay->getParentId(), $pay->getWaitingSince()], 'a step takes only what a plan has');
    }

    public function testWhatIsOnTheBoardOrWasTurnedDownIsNotWrittenAgain(): void
    {
        [$owner, $project] = $this->kitchen();
        $this->write($owner, $project, [['kind' => 'task', 'title' => 'Measure the room'], ['kind' => 'task', 'title' => 'Order the tiles']]);
        $tiles = $this->stored($project)[1];
        $tiles->setState(ProjectItem::STATE_DROPPED);
        $this->em->flush();

        $written = $this->write($owner, $project, [
            ['kind' => 'task', 'title' => 'measure  the ROOM'],
            ['kind' => 'task', 'title' => 'Order the tiles'],
            ['kind' => 'task', 'title' => 'Measure the room'],
            ['kind' => 'task', 'title' => 'Pick the fronts'],
            ['kind' => 'task', 'title' => 'Pick the fronts'],
        ]);

        self::assertSame(['Pick the fronts'], array_map(fn (array $change): string => (string) $this->items->findOneBy(['uuid' => $change['item']])?->getTitle(), $written['changes']));
        self::assertStringContainsString(ProjectPlanWriter::ON_BOARD, $written['skipped'][0]);
        self::assertStringContainsString(ProjectPlanWriter::TURNED_DOWN, $written['skipped'][1]);
        self::assertCount(4, $written['skipped']);
    }

    /**
     * "Undo" under a plan takes the answer back. Nobody said no to its
     * entries, so the same plan asked for again is written in full (#4211).
     */
    public function testAPlanTakenBackWithUndoIsWrittenAgainInFull(): void
    {
        [$owner, $project] = $this->kitchen();
        $plan = [
            ['kind' => 'task', 'title' => 'Measure the room'],
            ['kind' => 'task', 'title' => 'Order the tiles', 'day' => '2027-01-15'],
            ['kind' => 'date', 'title' => 'Fitter comes', 'day' => '2027-02-01'],
        ];
        $this->write($owner, $project, $plan);
        static::getContainer()->get(ProjectBoardUndo::class)->ofAnswer($project, (int) $owner->getId(), self::ANSWER);

        $again = $this->write($owner, $project, $plan, answerId: self::ANSWER + 2);

        self::assertSame([], $again['skipped']);
        self::assertCount(3, $again['changes']);
        $open = array_values(array_filter($this->stored($project), static fn (ProjectItem $item): bool => ProjectItem::STATE_OPEN === $item->getState()));
        self::assertSame(['Measure the room', 'Order the tiles', 'Fitter comes'], array_map(static fn (ProjectItem $item): string => $item->getTitle(), $open));

        static::getContainer()->get(ProjectBoardUndo::class)->ofAnswer($project, (int) $owner->getId(), self::ANSWER + 2);
        self::assertSame([], $this->write($owner, $project, $plan, answerId: self::ANSWER + 4)['skipped'], 'and a second time');
    }

    public function testAnEntryThePersonTurnedDownStaysOutOfAPlanThatWasUndone(): void
    {
        [$owner, $project] = $this->kitchen();
        $userId = (int) $owner->getId();
        $plan = [['kind' => 'task', 'title' => 'Measure the room'], ['kind' => 'task', 'title' => 'Order the tiles']];
        $this->write($owner, $project, $plan);
        // The person removes one entry themselves, then takes the rest of the answer back.
        $tiles = $this->stored($project)[1];
        $tiles->setState(ProjectItem::STATE_DROPPED);
        $this->em->persist(new ProjectItemLog((int) $project->getId(), (int) $tiles->getId(), ProjectItemLog::ACTION_DROPPED, null, $userId, ProjectBoardStage::WRITTEN));
        $this->em->flush();
        static::getContainer()->get(ProjectBoardUndo::class)->ofAnswer($project, $userId, self::ANSWER);

        $again = $this->write($owner, $project, $plan, answerId: self::ANSWER + 2);

        self::assertCount(1, $again['changes']);
        self::assertCount(1, $again['skipped']);
        self::assertStringContainsString('"Order the tiles": '.ProjectPlanWriter::TURNED_DOWN, $again['skipped'][0]);
    }

    public function testAFullBoardTakesNoMore(): void
    {
        [$owner, $project] = $this->kitchen();

        $written = $this->write($owner, $project, [
            ['kind' => 'task', 'title' => 'One'],
            ['kind' => 'task', 'title' => 'Two'],
            ['kind' => 'task', 'title' => 'Three'],
        ], maxItems: 2);

        self::assertCount(2, $written['changes']);
        self::assertSame(['"Three": '.ProjectPlanWriter::FULL], $written['skipped']);
        self::assertCount(2, $this->stored($project));
    }

    public function testTasksAndDatesAreWrittenBeforeWhatWasDecidedAndWhatItCosts(): void
    {
        [$owner, $project] = $this->kitchen();

        $written = $this->write($owner, $project, [
            ['kind' => 'decision', 'title' => 'Done within three months'],
            ['kind' => 'cost', 'title' => 'Budget', 'amount' => 12000],
            ['kind' => 'task', 'title' => 'Measure the room'],
            ['kind' => 'date', 'title' => 'Fitter comes', 'day' => '2027-02-01'],
            ['kind' => 'task', 'title' => 'Get three offers'],
        ], 3);

        self::assertSame(['Measure the room', 'Fitter comes', 'Get three offers'], array_map(static fn (ProjectItem $item): string => $item->getTitle(), $this->stored($project)), 'a full board keeps the steps');
        self::assertSame(['task', 'date', 'task'], array_column($written['changes'], 'kind'));
        self::assertCount(2, $written['skipped']);
    }

    public function testASuggestionTheBoardMadeFromTheSameMessageMakesWayForTheStepThatSaysItAgain(): void
    {
        [$owner, $project] = $this->kitchen();
        $sameTitle = $this->suggest($owner, $project, 'task', 'Get three offers', self::ANSWER);
        $sameAmount = $this->suggest($owner, $project, 'cost', 'Kitchen budget', self::ANSWER, '10000.00');
        $otherWords = $this->suggest($owner, $project, 'decision', 'Fitter booked', self::ANSWER);
        $this->suggest($owner, $project, 'task', 'Call Anna about the dog', self::ANSWER);
        $this->suggest($owner, $project, 'cost', 'Deposit', self::ANSWER, '500.00');
        $answered = $this->suggest($owner, $project, 'task', 'Ask the landlord', self::ANSWER);
        $answered->setState(ProjectItem::STATE_OPEN);
        $this->em->persist(new ProjectItemLog((int) $project->getId(), (int) $answered->getId(), ProjectItemLog::ACTION_ACCEPTED, null, (int) $owner->getId()));
        $this->suggest($owner, $project, 'decision', 'Gas hob stays', self::ANSWER - 1);
        $this->em->flush();
        $gone = [(int) $sameTitle->getId(), (int) $sameAmount->getId(), (int) $otherWords->getId()];

        $written = $this->write($owner, $project, [
            ['kind' => 'task', 'title' => 'Get three offers'],
            ['kind' => 'task', 'title' => 'Ask the landlord about the gas hob'],
            ['kind' => 'cost', 'title' => 'Total budget', 'amount' => 10000],
            ['kind' => 'decision', 'title' => 'Kitchen fitter is already booked'],
        ]);

        self::assertSame([], $written['skipped'], 'a suggestion does not stand in the way of the step that says it again');
        $this->em->clear();
        $stored = [];
        foreach ($this->stored($project) as $item) {
            $stored[$item->getTitle()] = $item->getState();
        }
        ksort($stored);
        self::assertSame([
            'Ask the landlord' => 'open',
            'Ask the landlord about the gas hob' => 'open',
            'Call Anna about the dog' => 'proposed',
            'Deposit' => 'proposed',
            'Gas hob stays' => 'proposed',
            'Get three offers' => 'open',
            'Kitchen fitter is already booked' => 'open',
            'Total budget' => 'open',
        ], $stored, 'what the plan does not say again, what the person answered and what an earlier answer suggested stay');
        $logs = static::getContainer()->get(ProjectItemLogRepository::class);
        foreach ($gone as $id) {
            self::assertNull($this->items->find($id));
            self::assertSame([], $logs->forItem($id));
        }
    }

    public function testOnAFullBoardAStepTakesThePlaceOfTheSuggestionItSaysAgain(): void
    {
        [$owner, $project] = $this->kitchen();
        $this->suggest($owner, $project, 'cost', 'Kitchen budget', self::ANSWER, '10000.00');

        $written = $this->write($owner, $project, [
            ['kind' => 'cost', 'title' => 'Total budget', 'amount' => 10000],
            ['kind' => 'task', 'title' => 'Get three offers'],
        ], 1);

        self::assertSame(['Total budget'], array_map(static fn (ProjectItem $item): string => $item->getTitle(), $this->stored($project)), 'the place of the suggestion goes to the step that says it again');
        self::assertSame(['"Get three offers": '.ProjectPlanWriter::FULL], $written['skipped']);
    }

    private function suggest(User $owner, Project $project, string $kind, string $title, int $messageId, ?string $amount = null): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $project->getId(), $kind, ProjectItem::STATE_PROPOSED, $title, ProjectItem::SOURCE_MESSAGE, (int) $owner->getId());
        $item->setAmount($amount);
        $this->em->persist($item);
        $this->em->flush();
        $row = new ProjectItemLog((int) $project->getId(), (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, (int) $owner->getId(), ProjectBoardStage::PROPOSED);
        $row->setMessageId($messageId);
        $this->em->persist($row);
        $this->em->flush();

        return $item;
    }

    /**
     * @param list<mixed> $steps
     *
     * @return array{changes: list<array{action: string, stage: int, item: string, kind: string}>, skipped: list<string>}
     */
    private function write(User $owner, Project $project, array $steps, int $maxItems = 1000, int $answerId = self::ANSWER): array
    {
        $rows = $this->createStub(ConfigRepository::class);
        $rows->method('getValue')->willReturnCallback(static fn (int $ownerId, string $group, string $setting): ?string => 'MAX_ITEMS' === $setting ? (string) $maxItems : null);
        $writer = new ProjectPlanWriter($this->items, new ProjectItemInput(), new ProjectItemChanger($this->items), new ProjectItemLimit($this->items, new ProjectsConfig($rows)), $this->em, new ProjectPlanSuggestions(static::getContainer()->get(ProjectItemLogRepository::class), $this->items, $this->em), static::getContainer()->get(ProjectPrivacy::class));

        return $writer->write($project, (int) $owner->getId(), self::QUESTION, $answerId, self::RUN, $steps, new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * @return array{User, Project}
     */
    private function kitchen(): array
    {
        $owner = $this->newUser('plan');
        $project = $this->newProject($owner, 'Kitchen');
        $this->em->flush();

        return [$owner, $project];
    }

    /**
     * @return list<ProjectItem> oldest first
     */
    private function stored(Project $project): array
    {
        return $this->items->findBy(['projectId' => (int) $project->getId()], ['id' => 'ASC']);
    }
}
