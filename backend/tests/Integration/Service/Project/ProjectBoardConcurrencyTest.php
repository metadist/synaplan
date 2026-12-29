<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Entity\User;
use App\Service\Project\Board\ProjectBoardOp;
use App\Service\Project\Board\ProjectBoardStage;
use App\Service\Project\Board\ProjectBoardUndo;
use App\Service\Project\Board\ProjectBoardWriter;
use App\Service\Project\Board\ProjectPlanWriter;
use App\Service\Project\Item\ProjectItemAnswers;
use App\Tests\Trait\ProjectFixturesTrait;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The person clicks on an item while the assistant writes to the board. A
 * second connection plays the person and commits in the middle of the
 * write. MariaDB refuses to lock or change a row that changed after the
 * transaction first read something, and everything the assistant wrote in
 * that transaction would be lost with it. The person commits for real, so
 * these tests commit too and clean up after.
 */
#[SkipDatabaseRollback]
final class ProjectBoardConcurrencyTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const ANSWER_ID = 987_654_341;
    private const ITEM_LOCK = '/^SELECT .* FROM BPROJECTITEMS .*FOR UPDATE/s';

    private EntityManagerInterface $em;
    private Connection $connection;
    private ?Connection $person = null;
    private bool $clicked = false;
    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->owner = $this->newUser('board-race');
        $this->project = $this->newProject($this->owner);
    }

    protected function tearDown(): void
    {
        $this->person?->close();
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $projectId = (int) $this->project->getId();
        $this->connection->delete('BPROJECTITEMLOG', ['BPROJECTID' => $projectId]);
        $this->connection->delete('BPROJECTITEMS', ['BPROJECTID' => $projectId]);
        $this->connection->delete('BPROJECTS', ['BID' => $projectId]);
        $this->connection->delete('BUSER', ['BID' => (int) $this->owner->getId()]);
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testAnItemThePersonTicksWhileTheAssistantWritesTakesNothingFromTheBoard(): void
    {
        $tiles = $this->item(ProjectItem::KIND_TASK, 'Order the tiles');
        $this->whenThePersonClicks(self::ITEM_LOCK, $tiles, ['BSTATE' => ProjectItem::STATE_DONE]);

        $changes = $this->write([
            self::op(ProjectBoardOp::ADD, 'task', null, 'Call the painter', ['title' => 'Call the painter']),
            self::op(ProjectBoardOp::UPDATE, 'task', 1, 'Order the tiles from Demir', ['title' => 'Order the tiles from Demir']),
        ], [$tiles]);

        self::assertTrue($this->clicked);
        self::assertSame(['added'], array_column($changes, 'action'), 'the new task stands, the ticked one is left alone');
        self::assertSame(['Call the painter' => 'open', 'Order the tiles' => 'done'], $this->stored());
    }

    public function testATaskThePersonTicksWhileTheAssistantMovesItsDateTakesNothingFromTheBoard(): void
    {
        $date = $this->item(ProjectItem::KIND_DATE, 'Measuring', '2027-01-11 09:00');
        $task = $this->item(ProjectItem::KIND_TASK, 'Clear the kitchen', null, $date);
        $this->whenThePersonClicks('/^SELECT .* FROM BPROJECTITEMS .*BPARENTID/s', $task, ['BSTATE' => ProjectItem::STATE_DONE]);

        $changes = $this->write([
            self::op(ProjectBoardOp::ADD, 'task', null, 'Call the painter', ['title' => 'Call the painter']),
            self::op(ProjectBoardOp::UPDATE, 'date', 1, 'Measuring is on 12 January at 9', ['startAt' => '2027-01-12T09:00:00+00:00']),
        ], [$date]);

        self::assertTrue($this->clicked);
        self::assertSame(['added', 'updated'], array_column($changes, 'action'));
        self::assertSame('done', $this->stored()['Clear the kitchen']);
    }

    public function testAnAnswerIsTakenBackWholeWhileThePersonClicks(): void
    {
        $first = $this->item(ProjectItem::KIND_TASK, 'Call the painter');
        $second = $this->item(ProjectItem::KIND_TASK, 'Order the tiles');
        foreach ([$first, $second] as $item) {
            $this->created($item, ProjectBoardStage::WRITTEN);
        }
        $this->whenThePersonClicks('/^SELECT .* FROM BPROJECTITEMLOG/s', $second, ['BSTATE' => ProjectItem::STATE_DONE], skip: 1);

        $result = static::getContainer()->get(ProjectBoardUndo::class)->ofAnswer($this->project, (int) $this->owner->getId(), self::ANSWER_ID);

        self::assertTrue($this->clicked);
        self::assertSame(['restored' => 2, 'kept' => 0], $result);
        self::assertSame(['Call the painter' => 'dropped', 'Order the tiles' => 'dropped'], $this->stored());
    }

    public function testASuggestionThePersonAnswersWhileAPlanIsWrittenDoesNotBreakThePlan(): void
    {
        $suggestion = $this->item(ProjectItem::KIND_TASK, 'Order the tiles', null, null, ProjectItem::STATE_PROPOSED);
        $this->created($suggestion, ProjectBoardStage::PROPOSED);
        $this->whenThePersonClicks('/^DELETE FROM BPROJECTITEMLOG/', $suggestion, ['BSTATE' => ProjectItem::STATE_OPEN]);

        $written = static::getContainer()->get(ProjectPlanWriter::class)->write($this->project, (int) $this->owner->getId(), self::ANSWER_ID, self::ANSWER_ID, null, [
            ['title' => 'Order the tiles', 'kind' => 'task'],
            ['title' => 'Call the painter', 'kind' => 'task'],
        ], new \DateTimeZone('UTC'));

        self::assertTrue($this->clicked);
        self::assertCount(2, $written['changes']);
        self::assertSame(['Call the painter' => 'open', 'Order the tiles' => 'open'], $this->stored());
    }

    public function testAProposalAnsweredInAnotherTabIsLeftAloneAndCounted(): void
    {
        $first = $this->item(ProjectItem::KIND_TASK, 'Call the painter', null, null, ProjectItem::STATE_PROPOSED);
        $second = $this->item(ProjectItem::KIND_TASK, 'Order the tiles', null, null, ProjectItem::STATE_PROPOSED);
        $this->whenThePersonClicks(self::ITEM_LOCK, $second, ['BSTATE' => ProjectItem::STATE_DROPPED]);

        $result = static::getContainer()->get(ProjectItemAnswers::class)->answer($this->project, (int) $this->owner->getId(), [
            'items' => [$first->getUuid(), $second->getUuid()],
            'answer' => ProjectItemAnswers::ACCEPT,
        ]);

        self::assertTrue($this->clicked);
        self::assertSame(1, $result['kept']);
        self::assertSame(['Call the painter' => 'open', 'Order the tiles' => 'dropped'], $this->stored());
    }

    /**
     * Changes the item once, on the person's own connection, right before
     * the statement is sent. A change that has to wait for the write gives
     * up after a second here; in production it waits for the commit.
     *
     * @param array<string, string> $change
     * @param int                   $skip   how many such statements pass first
     */
    private function whenThePersonClicks(string $statement, ProjectItem $item, array $change, int $skip = 0): void
    {
        $person = $this->person = DriverManager::getConnection($this->connection->getParams());
        $person->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $id = (int) $item->getId();

        $logger = static::getContainer()->get('monolog.logger.doctrine');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new class(function () use ($person, $id, $change): void {
            try {
                $person->update('BPROJECTITEMS', $change, ['BID' => $id]);
            } catch (LockWaitTimeoutException) {
                // The write holds the item.
            }
            $this->clicked = true;
        }, $statement, $skip) extends AbstractHandler {
            public function __construct(
                private readonly \Closure $click,
                private readonly string $statement,
                private int $skip,
            ) {
                parent::__construct(Level::Debug);
            }

            public function handle(LogRecord $record): bool
            {
                $sql = $record->context['sql'] ?? null;
                if (\is_string($sql) && 1 === preg_match($this->statement, $sql) && 0 === $this->skip--) {
                    ($this->click)();
                }

                return false;
            }
        });
    }

    /**
     * @param list<ProjectBoardOp> $ops
     * @param list<ProjectItem>    $listed
     *
     * @return list<array{action: string, stage: int, item: string, kind: string}>
     */
    private function write(array $ops, array $listed): array
    {
        $message = implode('. ', array_map(static fn (ProjectBoardOp $op): string => $op->quote, $ops));

        return static::getContainer()->get(ProjectBoardWriter::class)->write($this->project, (int) $this->owner->getId(), $message, self::ANSWER_ID, self::ANSWER_ID, $ops, $listed);
    }

    /** @param array<string, mixed> $fields */
    private static function op(string $op, string $kind, ?int $ref, string $quote, array $fields): ProjectBoardOp
    {
        return new ProjectBoardOp($op, $kind, $ref, ProjectBoardOp::SAID_STATED, ProjectBoardOp::FROM_MESSAGE, $quote, $fields);
    }

    private function item(string $kind, string $title, ?string $start = null, ?ProjectItem $parent = null, string $state = ProjectItem::STATE_OPEN): ProjectItem
    {
        $item = new ProjectItem(Uuid::v4()->toRfc4122(), (int) $this->project->getId(), $kind, $state, $title, ProjectItem::SOURCE_MESSAGE, (int) $this->owner->getId());
        if (null !== $start) {
            $item->setStartAt(new \DateTimeImmutable($start, new \DateTimeZone('UTC')));
        }
        if (null !== $parent) {
            $item->setParentId((int) $parent->getId());
            $item->setEndAt($parent->getStartAt());
        }
        $this->em->persist($item);
        $this->em->flush();

        return $item;
    }

    private function created(ProjectItem $item, int $stage): void
    {
        $row = new ProjectItemLog((int) $this->project->getId(), (int) $item->getId(), ProjectItemLog::ACTION_CREATED, null, (int) $this->owner->getId(), $stage);
        $row->setMessageId(self::ANSWER_ID);
        $this->em->persist($row);
        $this->em->flush();
    }

    /** @return array<string, string> title => state, as the database holds it */
    private function stored(): array
    {
        /** @var array<string, string> $states */
        $states = $this->connection->fetchAllKeyValue('SELECT BTITLE, BSTATE FROM BPROJECTITEMS WHERE BPROJECTID = ? ORDER BY BTITLE', [(int) $this->project->getId()]);

        return $states;
    }
}
