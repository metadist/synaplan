<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ProjectItemLogRepository;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\Board\ProjectBoardUndo;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Item\ProjectItemService;
use App\Service\Project\ProjectCurrency;
use App\Service\Project\ProjectService;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Undo" under the answer whose cost gave the project its currency takes
 * the currency back with the cost: the costs that were there read as
 * before. What was written or picked since is not overruled.
 */
final class ProjectCurrencyUndoTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const QUESTION = 9001;
    private const ANSWER = 9002;
    private const LATER_ANSWER = 9004;

    private EntityManagerInterface $em;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->beginTransaction();
        $this->owner = $this->newUser('project-currency-undo');
        $this->owner->setUserDetails(['language' => 'de']);
        $this->em->flush();
        $this->project = $this->newProject($this->owner);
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

    public function testUndoingTheCostThatGaveTheProjectItsCurrencyTakesTheCurrencyBack(): void
    {
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);
        self::assertSame('CHF', $this->stored());

        self::assertSame(['restored' => 1, 'kept' => 0], $this->undo());

        self::assertNull($this->stored(), 'the project reads in the account\'s currency again');
    }

    public function testUndoingANewAmountThatGaveTheProjectItsCurrencyTakesBoth(): void
    {
        $cost = $this->cost('Planning software', '500');

        $changes = $this->say('The planning software costs 650 USD now.', [
            new ProjectBoardOp(ProjectBoardOp::UPDATE, ProjectItem::KIND_COST, 1, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, 'The planning software costs 650 USD now', ['amount' => 650], null, 'USD'),
        ], [$cost]);
        self::assertSame(['updated'], array_column($changes, 'action'));
        self::assertSame('USD', $this->stored());
        $row = static::getContainer()->get(ProjectItemLogRepository::class)->latestOfItem((int) $cost->getId());
        self::assertSame('USD', $row?->getBefore()[ProjectCurrency::LEARNED] ?? null);

        self::assertSame(['restored' => 1, 'kept' => 0], $this->undo());

        $this->em->refresh($cost);
        self::assertSame('500.00', $cost->getAmount());
        self::assertNull($this->stored());
    }

    public function testACurrencyThatSomethingWasWrittenInSinceStays(): void
    {
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);
        $this->say('The lamp costs 90.', [self::said('Lamp', 90, null, 'The lamp costs 90')], [], self::LATER_ANSWER);

        self::assertSame(['restored' => 1, 'kept' => 0], $this->undo());

        self::assertSame('CHF', $this->stored(), 'the lamp was written in francs');
    }

    /**
     * More can be written under one answer after another answer wrote: a
     * reply to a question card brings the next entry. The last row of the
     * project is this answer's then, and the lamp of the other answer was
     * still written in francs.
     */
    public function testACurrencyAnotherAnswerWroteInStaysWhenThisAnswerWroteAgainAfterIt(): void
    {
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);
        $this->say('The lamp costs 90.', [self::said('Lamp', 90, null, 'The lamp costs 90')], [], self::LATER_ANSWER);
        $this->say('And the tiles cost 1200.', [self::said('Tiles', 1200, null, 'the tiles cost 1200')]);

        self::assertSame(['restored' => 2, 'kept' => 0], $this->undo());

        self::assertSame('CHF', $this->stored());
    }

    public function testACurrencyStaysWhenACostWasChangedByHandSince(): void
    {
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);
        $this->cost('Lamp', '90');

        self::assertSame(['restored' => 1, 'kept' => 0], $this->undo());

        self::assertSame('CHF', $this->stored(), 'the lamp was entered in francs');
    }

    /**
     * One answer wrote the same cost twice: first a note on it, then its
     * amount in dollars. The currency came with the second change. Undo
     * puts the cost back as it was before the first one and takes the
     * currency back with it.
     */
    public function testTheCurrencyIsTakenBackAlsoWhenItCameWithALaterChangeOfTheSameAnswer(): void
    {
        $cost = $this->cost('Planning software', '500');
        $renamed = $this->say('The planning software is due on delivery.', [
            new ProjectBoardOp(ProjectBoardOp::UPDATE, ProjectItem::KIND_COST, 1, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, 'The planning software is due on delivery', ['detail' => 'Due on delivery']),
        ], [$cost]);
        $priced = $this->say('The planning software costs 650 USD now.', [
            new ProjectBoardOp(ProjectBoardOp::UPDATE, ProjectItem::KIND_COST, 1, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, 'The planning software costs 650 USD now', ['amount' => 650], null, 'USD'),
        ], [$cost]);
        self::assertSame(['updated', 'updated'], [...array_column($renamed, 'action'), ...array_column($priced, 'action')]);
        self::assertSame('USD', $this->stored());

        self::assertSame(['restored' => 1, 'kept' => 0], $this->undo());

        $this->em->refresh($cost);
        self::assertSame([null, '500.00'], [$cost->getDetail(), $cost->getAmount()]);
        self::assertNull($this->stored());
    }

    /**
     * The person picked another currency and then the first one again. The
     * project holds what the cost taught it, but it is the person's choice
     * now: the log no longer says the currency was learned.
     */
    public function testTheSameCurrencyPickedAgainByThePersonStays(): void
    {
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);
        $projects = static::getContainer()->get(ProjectService::class);
        $projects->update($this->project, ['currency' => 'USD']);
        $projects->update($this->project, ['currency' => 'CHF']);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM BPROJECTITEMLOG WHERE BPROJECTID = ? AND BBEFORE IS NOT NULL', [$this->project->getId()]), 'the row that added the cost has no before again');
        $this->inANewRequest();

        self::assertSame(['restored' => 1, 'kept' => 0], $this->undo());

        self::assertSame('CHF', $this->stored());
    }

    /**
     * A pick takes only its own note out of the log: what a changed item
     * was before stays, and undo still puts it back.
     */
    public function testAPickLeavesTheRestOfTheLogAsItIs(): void
    {
        $cost = $this->cost('Planning software', '500');
        $this->say('The planning software costs 650 USD now.', [
            new ProjectBoardOp(ProjectBoardOp::UPDATE, ProjectItem::KIND_COST, 1, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, 'The planning software costs 650 USD now', ['amount' => 650], null, 'USD'),
        ], [$cost]);

        static::getContainer()->get(ProjectService::class)->update($this->project, ['currency' => 'USD', 'name' => 'Kitchen 2027']);

        $this->em->clear();
        $row = static::getContainer()->get(ProjectItemLogRepository::class)->latestOfItem((int) $cost->getId());
        self::assertNotNull($row);
        $before = $row->getBefore() ?? [];
        self::assertSame('500.00', $before['amount'] ?? null);
        self::assertArrayNotHasKey(ProjectCurrency::LEARNED, $before);
        self::assertSame(['USD', 'Kitchen 2027'], $this->em->getConnection()->fetchNumeric('SELECT BCURRENCY, BNAME FROM BPROJECTS WHERE BID = ?', [$this->project->getId()]));
    }

    public function testACurrencyThePersonPickedSinceStays(): void
    {
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);
        static::getContainer()->get(ProjectService::class)->update($this->project, ['currency' => 'USD']);

        $this->undo();

        self::assertSame('USD', $this->stored());
    }

    public function testASecondUndoLeavesACurrencyThePersonPickedAfterTheFirst(): void
    {
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);
        $this->undo();
        static::getContainer()->get(ProjectService::class)->update($this->project, ['currency' => 'CHF']);

        self::assertSame(['restored' => 0, 'kept' => 0], $this->undo());

        self::assertSame('CHF', $this->stored());
    }

    public function testUndoingACostInAProjectThatHadItsCurrencyLeavesTheCurrency(): void
    {
        static::getContainer()->get(ProjectService::class)->update($this->project, ['currency' => 'CHF']);
        $this->say('The kitchen from Steinwerk costs 8400 CHF.', [self::said('Kitchen from Steinwerk', 8400, 'CHF', 'The kitchen from Steinwerk costs 8400 CHF')]);

        self::assertSame(['restored' => 1, 'kept' => 0], $this->undo());

        self::assertSame('CHF', $this->stored());
    }

    /** Undo is a request of its own: it has loaded nothing of what the answer and the pick wrote. */
    private function inANewRequest(): void
    {
        $projectId = $this->project->getId();
        $this->em->clear();
        $this->project = $this->em->find(Project::class, $projectId) ?? throw new \LogicException('The project is gone.');
    }

    /**
     * @return array{restored: int, kept: int}
     */
    private function undo(): array
    {
        return static::getContainer()->get(ProjectBoardUndo::class)->ofAnswer($this->project, (int) $this->owner->getId(), self::ANSWER);
    }

    private function stored(): ?string
    {
        $stored = $this->em->getConnection()->fetchOne('SELECT BCURRENCY FROM BPROJECTS WHERE BID = ?', [$this->project->getId()]);

        return \is_string($stored) ? $stored : null;
    }

    private function cost(string $title, string $amount): ProjectItem
    {
        $created = static::getContainer()->get(ProjectItemService::class)->createAll($this->project, (int) $this->owner->getId(), [
            ['kind' => 'cost', 'title' => $title, 'amount' => $amount],
        ]);

        return $created[0];
    }

    /**
     * @param list<ProjectBoardOp> $ops
     * @param list<ProjectItem>    $listed
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    private function say(string $message, array $ops, array $listed = [], int $answer = self::ANSWER): array
    {
        return static::getContainer()->get(ProjectBoardWriter::class)->write($this->project, (int) $this->owner->getId(), $message, self::QUESTION, $answer, $ops, $listed);
    }

    private static function said(string $title, int $amount, ?string $currency, string $quote): ProjectBoardOp
    {
        return new ProjectBoardOp(ProjectBoardOp::ADD, ProjectItem::KIND_COST, null, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, $quote, ['title' => $title, 'amount' => $amount], null, $currency);
    }
}
