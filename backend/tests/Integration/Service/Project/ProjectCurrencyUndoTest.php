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
