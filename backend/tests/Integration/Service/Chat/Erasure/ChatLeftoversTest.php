<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\DeletedChatApprovals;
use App\Repository\LeftoverChatRows;
use App\Repository\MessageDigestRepository;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\Erasure\ChatDesktopJobEraser;
use App\Service\Chat\Erasure\ChatDigestEraser;
use App\Service\Chat\Erasure\ChatLeftovers;
use App\Service\Chat\Erasure\ChatSummaryEraser;
use App\Service\Chat\Erasure\ChatWidgetSessionEraser;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunTraces;
use App\Service\Chat\Loop\LeftoverChatRuns;
use App\Service\Digest\MessageDigestConfig;
use App\Service\Digest\MessageDigestMaintenance;
use App\Service\Digest\MessageDigestService;
use App\Service\VectorSearch\QdrantClientInterface;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the nightly job takes of chats that are gone, besides their runs, and
 * above all what it leaves alone: nothing it deletes comes back.
 */
final class ChatLeftoversTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private const OLD = LeftoverChatRuns::MIN_AGE_SECONDS + 60;
    private const TEXT = 'What was said';
    private const RUN = '01AAAAAAAAAAAAAAAAAAAAAAAA';

    private EntityManagerInterface $em;
    private Connection $db;
    private int $ownerId;
    private int $gone;
    private int $kept;
    private int $keptMessage;

    /** @var list<list<string>> the points Qdrant was asked to delete */
    private array $points = [];
    private bool $qdrantIsAway = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $owner = $this->newUser('chat-leftovers');
        self::assertInstanceOf(User::class, $owner);
        $this->ownerId = (int) $owner->getId();
        $this->gone = $this->chat();
        $this->db->delete('BCHATS', ['BID' => $this->gone]);
        $this->kept = $this->chat();
        $this->keptMessage = $this->message($this->kept);
        // What is newer than everything else is not taken for deleted.
        $this->chat();
        $this->message(null);
        $this->runRow('7AAAAAAAAAAAAAAAAAAAAAAAAA');
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testWhatADeletedChatLeftGoesAndAnotherChatKeepsAll(): void
    {
        $left = $this->oneOfEach($this->gone);
        $ofAMessage = $this->approval('chat:'.$this->deletedMessage());
        $ofARun = $this->approval('chat_run:'.self::RUN);
        $this->oneOfEach($this->kept);
        $before = $this->rowsOf($this->kept);

        self::assertSame(['runs' => 0, 'approvals' => 2, 'jobs' => 1, 'digests' => 1, 'summaries' => 1, 'sessions' => 1], $this->leftovers()->count());
        self::assertSame(['runs' => 0, 'steps' => 0, 'approvals' => 2, 'jobs' => 1, 'digests' => 1, 'summaries' => 1, 'sessions' => 1], $this->leftovers()->delete(10));

        self::assertSame([[], [], [], []], array_values($this->rowsOf($this->gone)));
        self::assertSame([[MessageDigestService::qdrantPointId($this->ownerId, $left['BMESSAGEDIGESTS'])]], $this->points);
        $session = $this->row('BWIDGET_SESSIONS', $left['BWIDGET_SESSIONS']);
        self::assertSame([null, null, 0], [$session['BCHATID'], $session['BTITLE'], (int) $session['BMESSAGECOUNT']], 'The visitor is known again, the conversation is not.');
        foreach ([$ofAMessage, $ofARun] as $id) {
            $approval = $this->row('BAPPROVALS', $id);
            self::assertSame(['mail_send', Approval::STATUS_EXECUTED, null, null], [$approval['BTOOL'], $approval['BSTATUS'], $approval['BARGS'], $approval['BPREVIEW']]);
        }
        self::assertSame($before, $this->rowsOf($this->kept));
        self::assertSame(['runs' => 0, 'approvals' => 0, 'jobs' => 0, 'digests' => 0, 'summaries' => 0, 'sessions' => 0], $this->leftovers()->count());
    }

    /**
     * @return iterable<string, array{\Closure(self): int, 1?: int}> the chat the rows name, and how old they are
     */
    public static function maybeStillNeeded(): iterable
    {
        yield 'the chat exists' => [static fn (self $test): int => $test->kept];
        yield 'the chat exists and nobody has written in it' => [static function (self $test): int {
            $chatId = $test->chat();
            $test->chat();

            return $chatId;
        }];
        yield 'younger than a day' => [static fn (self $test): int => $test->gone, LeftoverChatRuns::MIN_AGE_SECONDS - 120];
        yield 'newer than every chat' => [static fn (self $test): int => 1 + (int) $test->db->fetchOne('SELECT MAX(BID) FROM BCHATS')];
        yield 'no chat' => [static fn (): int => 0];
        yield 'a message still names it' => [static function (self $test): int {
            $test->db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            try {
                $test->message($test->gone);
            } finally {
                $test->db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
            }

            return $test->gone;
        }];
    }

    /**
     * @param \Closure(self): int $chat
     */
    #[DataProvider('maybeStillNeeded')]
    public function testWhatMayStillBeNeededStays(\Closure $chat, int $age = self::OLD): void
    {
        $chatId = $chat($this);
        $this->oneOfEach($chatId, $age);
        $before = $this->rowsOf($chatId);

        self::assertSame(0, array_sum($this->leftovers()->count()));
        self::assertSame(0, array_sum($this->leftovers()->delete(10)));

        self::assertSame($before, $this->rowsOf($chatId));
        self::assertSame([], $this->points);
    }

    /**
     * @return iterable<string, array{\Closure(self): string, 1?: int}> who asked, and how long ago
     */
    public static function othersWhoAsked(): iterable
    {
        yield 'nobody: asked without a message' => [static fn (): string => 'chat:0'];
        yield 'a call from outside' => [static fn (): string => 'hub:'.self::RUN];
        yield 'a call from outside that looks like a message' => [static fn (self $test): string => 'hub:'.$test->deletedMessage()];
        yield 'a saved task' => [static fn (self $test): string => 'task_run:'.$test->deletedMessage()];
        yield 'a message that exists' => [static fn (self $test): string => 'chat:'.$test->keptMessage];
        yield 'a message newer than every message' => [static fn (self $test): string => 'chat:'.(1 + (int) $test->db->fetchOne('SELECT MAX(BID) FROM BMESSAGES'))];
        yield 'a message, less than a day ago' => [static fn (self $test): string => 'chat:'.$test->deletedMessage(), LeftoverChatRuns::MIN_AGE_SECONDS - 120];
        yield 'a run that exists' => [static function (self $test): string {
            $test->runRow(self::RUN);

            return 'chat_run:'.self::RUN;
        }];
        yield 'a run newer than every run' => [static fn (): string => 'chat_run:7ZZZZZZZZZZZZZZZZZZZZZZZZZ'];
        yield 'a run a message still names' => [static function (self $test): string {
            $test->insert('BMESSAGEMETA', ['BMESSAGEID' => $test->keptMessage, 'BMETAKEY' => ChatRunDelivery::META, 'BMETAVALUE' => self::RUN]);

            return 'chat_run:'.self::RUN;
        }];
        yield 'something that is no run' => [static fn (): string => 'chat_run:1'];
    }

    /**
     * @param \Closure(self): string $requestedBy
     */
    #[DataProvider('othersWhoAsked')]
    public function testAnApprovalOfSomebodyElseKeepsWhatWasAskedFor(\Closure $requestedBy, int $age = self::OLD): void
    {
        $id = $this->approval($requestedBy($this), $age);
        $before = $this->row('BAPPROVALS', $id);

        self::assertSame(0, array_sum($this->leftovers()->count()));
        self::assertSame(0, array_sum($this->leftovers()->delete(10)));

        self::assertSame($before, $this->row('BAPPROVALS', $id));
    }

    public function testAnApprovalThatStillWaitsIsClosed(): void
    {
        $id = $this->approval('chat:'.$this->deletedMessage(), status: Approval::STATUS_PENDING);

        self::assertSame(1, $this->leftovers()->delete(10)['approvals']);

        $row = $this->row('BAPPROVALS', $id);
        self::assertSame([Approval::STATUS_EXPIRED, DeletedChatApprovals::CHAT_DELETED, null], [$row['BSTATUS'], $row['BRESULTREF'], $row['BARGS']]);
    }

    /** The row is how the job finds the point again, so it goes last. A deleted chat can leave such a row too. */
    public function testADigestWaitsWithoutItsTitleUntilQdrantIsBack(): void
    {
        $this->qdrantIsAway = true;
        $id = $this->oneOfEach($this->gone)['BMESSAGEDIGESTS'];
        $forgotten = $this->digest($this->gone, '');

        self::assertSame(0, $this->leftovers()->delete(10)['digests']);
        self::assertSame(['', 0], [$this->row('BMESSAGEDIGESTS', $id)['BTITLE'], (int) $this->row('BMESSAGEDIGESTS', $id)['BACTIVE']]);
        self::assertSame(2, $this->leftovers()->count()['digests']);

        $this->qdrantIsAway = false;
        self::assertSame(2, $this->leftovers()->delete(10)['digests']);
        self::assertSame([], $this->rowsOf($this->gone)['BMESSAGEDIGESTS']);
        self::assertEqualsCanonicalizing([MessageDigestService::qdrantPointId($this->ownerId, $id), MessageDigestService::qdrantPointId($this->ownerId, $forgotten)], $this->points[0]);
    }

    /** Each page would wait for the connection again. */
    public function testTheOtherPagesWaitToo(): void
    {
        $this->qdrantIsAway = true;
        for ($page = 0; $page < 2; ++$page) {
            $this->digest($this->deletedChat(), 'Page '.$page);
        }

        self::assertSame(0, $this->leftovers(pageSize: 1)->delete(10)['digests']);
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM BMESSAGEDIGESTS WHERE BUSERID = ? AND BTITLE LIKE 'Page%'", [$this->ownerId]));
    }

    public function testANightTakesNoMoreThanItsLimitOfEachKind(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->oneOfEach($this->deletedChat());
            $this->approval('chat:'.$this->deletedMessage());
        }

        $twoOfEach = ['approvals' => 2, 'jobs' => 2, 'digests' => 2, 'summaries' => 2, 'sessions' => 2];
        self::assertSame(['runs' => 0, 'steps' => 0, ...$twoOfEach], $this->leftovers()->delete(2));
        self::assertSame(['runs' => 0, ...array_map(static fn (int $of3): int => 3 - $of3, $twoOfEach)], $this->leftovers()->count());
        self::assertSame(['runs' => 0, 'steps' => 0, ...array_map(static fn (int $of3): int => 3 - $of3, $twoOfEach)], $this->leftovers(pageSize: 1)->delete(2));
    }

    public function testMoreThanOnePageGoes(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->oneOfEach($this->deletedChat());
            $this->approval('chat:'.$this->deletedMessage());
        }

        self::assertSame(['runs' => 0, 'steps' => 0, 'approvals' => 3, 'jobs' => 3, 'digests' => 3, 'summaries' => 3, 'sessions' => 3], $this->leftovers(pageSize: 1)->delete(10));
    }

    /** As after a restore, or an update that changed one of the tables. */
    public function testNothingGoesWhileTheTablesAreNew(): void
    {
        $this->oneOfEach($this->gone);
        $id = $this->approval('chat:'.$this->deletedMessage());
        $before = [$this->rowsOf($this->gone), $this->row('BAPPROVALS', $id)];
        $leftovers = $this->leftovers(settledAfterSeconds: 100 * 366 * 86400);

        self::assertFalse($leftovers->mayDelete());
        self::assertSame(0, array_sum($leftovers->delete(10)));

        self::assertSame($before, [$this->rowsOf($this->gone), $this->row('BAPPROVALS', $id)]);
        self::assertSame([], $this->points);
    }

    /** The database of the tests may be minutes old, so the age of its tables is not asked for unless a test does. */
    private function leftovers(int $settledAfterSeconds = 0, int $pageSize = 100): ChatLeftovers
    {
        $container = static::getContainer();
        $qdrant = $this->createStub(QdrantClientInterface::class);
        $qdrant->method('deleteDigests')->willReturnCallback(function (array $points): void {
            if ($this->qdrantIsAway) {
                throw new \RuntimeException('Connection refused');
            }
            $this->points[] = $points;
        });
        $digests = new MessageDigestMaintenance($container->get(MessageDigestRepository::class), $container->get(MessageDigestConfig::class), $qdrant, new NullLogger(), $container->get(MessageRepository::class));
        $approvals = $container->get(DeletedChatApprovals::class);

        return new ChatLeftovers(
            $this->db,
            new LeftoverChatRuns($this->db, $container->get(ChatRepository::class), $container->get(RunRepository::class), $container->get(RunStepRepository::class), $container->get(ChatRunTraces::class), $approvals, $settledAfterSeconds),
            new LeftoverChatRows($this->db),
            $approvals,
            $container->get(ChatDesktopJobEraser::class),
            new ChatDigestEraser($digests),
            $container->get(ChatSummaryEraser::class),
            $container->get(ChatWidgetSessionEraser::class),
            new NullLogger(),
            $pageSize,
        );
    }

    /**
     * @return array<string, int> the row in each table that names a chat, by table
     */
    private function oneOfEach(int $chatId, int $age = self::OLD): array
    {
        $created = time() - $age;

        return [
            'BDESKTOPJOBS' => $this->insert('BDESKTOPJOBS', ['BOWNERID' => $this->ownerId, 'BCHATID' => $chatId, 'BTYPE' => 'skill.run', 'BSTATUS' => 'succeeded', 'BINPUT' => '{"prompt":"'.self::TEXT.'"}', 'BCREATED' => $created]),
            'BMESSAGEDIGESTS' => $this->digest($chatId, self::TEXT, $created),
            'BCHATSUMMARIES' => $this->insert('BCHATSUMMARIES', ['BUSERID' => $this->ownerId, 'BCHATID' => $chatId, 'BSUMMARY' => self::TEXT, 'BUPDATED' => $created]),
            'BWIDGET_SESSIONS' => $this->insert('BWIDGET_SESSIONS', ['BWIDGETID' => 'wdg_leftovers', 'BSESSIONID' => 'sess_'.$chatId, 'BCHATID' => $chatId, 'BTITLE' => self::TEXT, 'BMESSAGECOUNT' => 3, 'BLASTMESSAGE' => $created, 'BCREATED' => $created]),
        ];
    }

    private function digest(int $chatId, string $title, ?int $created = null): int
    {
        $id = random_int(1_000_000_000, 2_000_000_000);

        return $this->insert('BMESSAGEDIGESTS', ['BID' => $id, 'BUSERID' => $this->ownerId, 'BCHATID' => $chatId, 'BMESSAGEID' => $id, 'BTITLE' => $title, 'BCHANNEL' => 'web', 'BACTIVE' => '' === $title ? 0 : 1, 'BCREATED' => $created ?? time() - self::OLD]);
    }

    private function approval(string $requestedBy, int $age = self::OLD, string $status = Approval::STATUS_EXECUTED): int
    {
        return $this->insert('BAPPROVALS', ['BOWNERID' => $this->ownerId, 'BREQUESTEDBY' => $requestedBy, 'BTOOL' => 'mail_send', 'BSIDEEFFECT' => 'write', 'BSTATUS' => $status, 'BARGS' => '{"body":"'.self::TEXT.'"}', 'BPREVIEW' => self::TEXT, 'BCREATED' => time() - $age, 'BEXPIRESAT' => time() + 3600]);
    }

    private function chat(): int
    {
        $chat = (new Chat())->setUserId($this->ownerId)->setTitle('Leftovers');
        $this->em->persist($chat);
        $this->em->flush();

        return (int) $chat->getId();
    }

    /** A chat that went without what hung on it, and a newer one. */
    private function deletedChat(): int
    {
        $chatId = $this->chat();
        $this->db->delete('BCHATS', ['BID' => $chatId]);
        $this->chat();

        return $chatId;
    }

    private function message(?int $chatId): int
    {
        return $this->insert('BMESSAGES', ['BUSERID' => $this->ownerId, 'BCHATID' => $chatId, 'BTEXT' => self::TEXT, 'BDIRECT' => 'IN', 'BSTATUS' => 'complete', 'BUNIXTIMES' => time()]);
    }

    /** A message that went with its chat, and a newer one. */
    private function deletedMessage(): int
    {
        $id = $this->message(null);
        $this->db->delete('BMESSAGES', ['BID' => $id]);
        $this->message(null);

        return $id;
    }

    private function runRow(string $runId): void
    {
        $this->insert('BRUNS', ['BUUID' => $runId, 'BKIND' => 'chat', 'BUSERID' => $this->ownerId, 'BCHATID' => $this->kept, 'BORIGIN' => 'chat', 'BSTATUS' => 'completed', 'BCREATED' => time()]);
    }

    /**
     * @param array<string, int|string|null> $row
     */
    private function insert(string $table, array $row): int
    {
        foreach ($this->db->fetchAllAssociative(
            "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'",
            [$table],
        ) as $column) {
            $row += [(string) $column['COLUMN_NAME'] => str_contains((string) $column['DATA_TYPE'], 'int') ? 0 : ('datetime' === $column['DATA_TYPE'] ? '2026-01-01 00:00:00' : '')];
        }
        $this->db->insert($table, $row);

        return (int) ($row['BID'] ?? $this->db->lastInsertId());
    }

    /**
     * @return array<string, list<array<string, mixed>>> what names the chat, by table
     */
    private function rowsOf(int $chatId): array
    {
        $rows = [];
        foreach (['BDESKTOPJOBS', 'BMESSAGEDIGESTS', 'BCHATSUMMARIES', 'BWIDGET_SESSIONS'] as $table) {
            $rows[$table] = $this->db->fetchAllAssociative('SELECT * FROM '.$table.' WHERE BCHATID = ?', [$chatId]);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $table, int $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM '.$table.' WHERE BID = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }
}
