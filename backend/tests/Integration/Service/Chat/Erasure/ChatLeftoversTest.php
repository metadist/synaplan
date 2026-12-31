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
use App\Tests\Trait\InterceptsSqlTrait;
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
    use InterceptsSqlTrait;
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
    private int $asked = 0;
    private ?\Closure $whileQdrantDeletes = null;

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

        self::assertSame(['runs' => 0, 'approvals' => 2, 'jobs' => 1, 'summaries' => 1, 'sessions' => 1, 'digests' => 1], $this->leftovers()->count());
        self::assertSame(['runs' => 0, 'steps' => 0, 'approvals' => 2, 'jobs' => 1, 'summaries' => 1, 'sessions' => 1, 'digests' => 1], $this->leftovers()->delete(10));

        self::assertSame([[], [], [], []], array_values($this->rowsOf($this->gone)));
        self::assertSame([[MessageDigestService::qdrantPointId($this->ownerId, $left['BMESSAGEDIGESTS'])]], $this->points);
        $session = $this->row('BWIDGET_SESSIONS', $left['BWIDGET_SESSIONS']);
        self::assertSame([null, null, 0], [$session['BCHATID'], $session['BTITLE'], (int) $session['BMESSAGECOUNT']], 'The visitor is known again, the conversation is not.');
        foreach ([$ofAMessage, $ofARun] as $id) {
            $approval = $this->row('BAPPROVALS', $id);
            self::assertSame(['mail_send', Approval::STATUS_EXECUTED, null, null], [$approval['BTOOL'], $approval['BSTATUS'], $approval['BARGS'], $approval['BPREVIEW']]);
        }
        self::assertSame($before, $this->rowsOf($this->kept));
        self::assertSame(['runs' => 0, 'approvals' => 0, 'jobs' => 0, 'summaries' => 0, 'sessions' => 0, 'digests' => 0], $this->leftovers()->count());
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
        yield 'no chat is loaded yet' => [static function (self $test): int {
            $test->withoutForeignKeys(static fn () => $test->db->executeStatement('DELETE FROM BCHATS'));

            return $test->kept;
        }];
        yield 'a message still names it' => [static function (self $test): int {
            $test->withoutForeignKeys(static fn () => $test->message($test->gone));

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
        yield 'a number no message can have' => [static fn (): string => 'chat:99999999999999999999'];
        yield 'a call from outside' => [static fn (): string => 'hub:'.self::RUN];
        yield 'a call from outside that looks like a message' => [static fn (self $test): string => 'hub:'.$test->deletedMessage()];
        yield 'a saved task' => [static fn (self $test): string => 'task_run:'.$test->deletedMessage()];
        yield 'a message that exists' => [static fn (self $test): string => 'chat:'.$test->keptMessage];
        yield 'a message newer than every message' => [static fn (self $test): string => 'chat:'.(1 + (int) $test->db->fetchOne('SELECT MAX(BID) FROM BMESSAGES'))];
        yield 'a message, less than a day ago' => [static fn (self $test): string => 'chat:'.$test->deletedMessage(), LeftoverChatRuns::MIN_AGE_SECONDS - 120];
        yield 'a message that is not loaded yet, its details are' => [static function (self $test): string {
            $id = $test->deletedMessage();
            $test->withoutForeignKeys(static fn () => $test->insert('BMESSAGEMETA', ['BMESSAGEID' => $id, 'BMETAKEY' => 'topic', 'BMETAVALUE' => 'chat']));

            return 'chat:'.$id;
        }];
        yield 'no message is loaded yet' => [static function (self $test): string {
            $test->withoutForeignKeys(static fn () => $test->db->executeStatement('DELETE FROM BMESSAGES'));

            return 'chat:'.$test->keptMessage;
        }];
        yield 'no run is loaded yet' => [static function (self $test): string {
            $test->db->executeStatement('DELETE FROM BRUNS');

            return 'chat_run:'.self::RUN;
        }];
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

    /** Each account would wait for the connection again. */
    public function testQdrantThatIsAwayIsAskedOnce(): void
    {
        $this->qdrantIsAway = true;
        $this->digest($this->gone, self::TEXT);
        $this->digest($this->deletedChat(), self::TEXT, ownerId: (int) $this->newUser('chat-leftovers-other')->getId());

        self::assertSame(0, $this->leftovers()->delete(10)['digests']);

        self::assertSame(1, $this->asked);
        self::assertSame(2, $this->leftovers()->count()['digests']);
    }

    /** Else the title of the second one would stay for as long as Qdrant is away, or for good where there is none. */
    public function testEveryDigestLosesItsTitleWhileQdrantIsAway(): void
    {
        $this->qdrantIsAway = true;
        $ids = [$this->digest($this->gone, self::TEXT), $this->digest($this->gone, self::TEXT)];

        $this->leftovers()->delete(1);
        $this->leftovers()->delete(1);

        self::assertSame(['', ''], array_map(fn (int $id): mixed => $this->row('BMESSAGEDIGESTS', $id)['BTITLE'], $ids));

        $this->qdrantIsAway = false;
        self::assertSame([1, 1], [$this->leftovers()->delete(1)['digests'], $this->leftovers()->delete(1)['digests']]);
        self::assertSame(0, $this->leftovers()->count()['digests']);
    }

    /** Old releases only took the messages out of their chat. Without its digest such a message would be digested again. */
    public function testADigestStaysWithItsMessage(): void
    {
        $id = $this->digest($this->gone, self::TEXT, messageId: $this->keptMessage);
        $before = $this->row('BMESSAGEDIGESTS', $id);

        self::assertSame(0, array_sum($this->leftovers()->count()));
        self::assertSame(0, $this->leftovers()->delete(10)['digests']);

        self::assertSame($before, $this->row('BMESSAGEDIGESTS', $id));
    }

    public function testANightTakesNoMoreThanItsLimitOfEachKind(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->oneOfEach($this->deletedChat());
            $this->approval('chat:'.$this->deletedMessage());
        }

        $kinds = ['approvals', 'jobs', 'summaries', 'sessions', 'digests'];
        self::assertSame(['runs' => 0, 'steps' => 0, ...array_fill_keys($kinds, 2)], $this->leftovers()->delete(2));
        self::assertSame(['runs' => 0, ...array_fill_keys($kinds, 1)], $this->leftovers()->count());
        self::assertSame(['runs' => 0, 'steps' => 0, ...array_fill_keys($kinds, 1)], $this->leftovers()->delete(2));
    }

    /** A chat can have asked for many jobs; what hangs on one chat goes together. */
    public function testTheLimitCountsRowsNotChats(): void
    {
        foreach ([$this->gone, $this->deletedChat(), $this->deletedChat()] as $chatId) {
            $this->oneOfEach($chatId);
            $this->insert('BDESKTOPJOBS', ['BOWNERID' => $this->ownerId, 'BCHATID' => $chatId, 'BSTATUS' => 'failed', 'BCREATED' => time() - self::OLD]);
        }

        self::assertSame(4, $this->leftovers()->delete(3)['jobs']);
        self::assertSame(2, $this->leftovers()->count()['jobs']);
    }

    /** Finding leftovers reads whole tables, and a chat can be back by the end of it. */
    public function testAChatThatIsBackKeepsItsRows(): void
    {
        $this->oneOfEach($this->gone);
        $before = $this->rowsOf($this->gone);
        $this->beforeSql('/^SELECT BID FROM BCHATS WHERE BID IN/', $this->restoreTheChat(...));

        self::assertSame(0, array_sum($this->leftovers()->delete(10)));

        self::assertSame($before, $this->rowsOf($this->gone));
    }

    public function testAChatThatIsBackKeepsItsDigest(): void
    {
        $id = $this->digest($this->gone, self::TEXT);
        $before = $this->row('BMESSAGEDIGESTS', $id);
        $this->beforeSql('/^SELECT t\.BID, t\.BUSERID FROM BMESSAGEDIGESTS t .* t\.BID IN/', $this->restoreTheChat(...));

        self::assertSame(0, $this->leftovers()->delete(10)['digests']);

        self::assertSame($before, $this->row('BMESSAGEDIGESTS', $id));
    }

    public function testAMessageAndARunThatAreBackKeepTheirApprovals(): void
    {
        $messageId = $this->deletedMessage();
        $ids = [$this->approval('chat:'.$messageId), $this->approval('chat_run:'.self::RUN)];
        $left = $this->approval('chat:'.$this->deletedMessage());
        $before = array_map(fn (int $id): array => $this->row('BAPPROVALS', $id), $ids);
        $this->beforeSql('/^SELECT a\.BID FROM BAPPROVALS a WHERE a\.BID IN/', function () use ($messageId): bool {
            $this->message(null, $messageId);
            $this->runRow(self::RUN);

            return true;
        });

        self::assertSame(1, $this->leftovers()->delete(10)['approvals']);

        self::assertSame($before, array_map(fn (int $id): array => $this->row('BAPPROVALS', $id), $ids));
        self::assertNull($this->row('BAPPROVALS', $left)['BARGS']);
    }

    /** The rows are committed, the points are being deleted, and a backup brings the digest back. */
    public function testADigestThatIsBackAfterTheCommitStays(): void
    {
        $id = $this->digest($this->gone, self::TEXT);
        $this->whileQdrantDeletes = fn () => $this->db->update('BMESSAGEDIGESTS', ['BTITLE' => self::TEXT, 'BACTIVE' => 1], ['BID' => $id]);

        self::assertSame(0, $this->leftovers()->delete(10)['digests']);

        self::assertSame(self::TEXT, $this->row('BMESSAGEDIGESTS', $id)['BTITLE']);
    }

    public function testAKindThatFailsDoesNotKeepTheOthers(): void
    {
        $this->oneOfEach($this->gone);
        $approval = $this->approval('chat:'.$this->deletedMessage());
        $this->refuseSqlOnce('/^DELETE FROM BDESKTOPJOBS/');

        self::assertSame(['runs' => 0, 'steps' => 0, 'approvals' => 1, 'jobs' => null, 'summaries' => 1, 'sessions' => 1, 'digests' => 1], $this->leftovers()->delete(10));

        self::assertNull($this->row('BAPPROVALS', $approval)['BARGS']);
        self::assertSame(1, $this->leftovers()->delete(10)['jobs']);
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
    private function leftovers(int $settledAfterSeconds = 0): ChatLeftovers
    {
        $container = static::getContainer();
        $qdrant = $this->createStub(QdrantClientInterface::class);
        $qdrant->method('deleteDigests')->willReturnCallback(function (array $points): void {
            ++$this->asked;
            if ($this->qdrantIsAway) {
                throw new \RuntimeException('Connection refused');
            }
            $this->points[] = $points;
            null === $this->whileQdrantDeletes || ($this->whileQdrantDeletes)();
        });
        $digests = new MessageDigestMaintenance($container->get(MessageDigestRepository::class), $container->get(MessageDigestConfig::class), $qdrant, new NullLogger(), $container->get(MessageRepository::class));
        $approvals = $container->get(DeletedChatApprovals::class);

        return new ChatLeftovers(
            $this->db,
            new LeftoverChatRuns($this->db, $container->get(ChatRepository::class), $container->get(RunRepository::class), $container->get(RunStepRepository::class), $container->get(ChatRunTraces::class), $approvals, $settledAfterSeconds),
            new LeftoverChatRows($this->db),
            $approvals,
            $container->get(ChatDesktopJobEraser::class),
            $container->get(ChatSummaryEraser::class),
            $container->get(ChatWidgetSessionEraser::class),
            $digests,
            new NullLogger(),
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

    private function digest(int $chatId, string $title, ?int $created = null, ?int $ownerId = null, ?int $messageId = null): int
    {
        // Newer than every message of the tests, so it names none of them.
        $id = random_int(1_000_000_000, 2_000_000_000);

        return $this->insert('BMESSAGEDIGESTS', ['BID' => $id, 'BUSERID' => $ownerId ?? $this->ownerId, 'BCHATID' => $chatId, 'BMESSAGEID' => $messageId ?? $id, 'BTITLE' => $title, 'BCHANNEL' => 'web', 'BACTIVE' => '' === $title ? 0 : 1, 'BCREATED' => $created ?? time() - self::OLD]);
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

    private function restoreTheChat(): bool
    {
        $this->insert('BCHATS', ['BID' => $this->gone, 'BUSERID' => $this->ownerId]);

        return true;
    }

    /** A chat that went without what hung on it, and a newer one. */
    private function deletedChat(): int
    {
        $chatId = $this->chat();
        $this->db->delete('BCHATS', ['BID' => $chatId]);
        $this->chat();

        return $chatId;
    }

    private function message(?int $chatId, ?int $id = null): int
    {
        return $this->insert('BMESSAGES', [...(null === $id ? [] : ['BID' => $id]), 'BUSERID' => $this->ownerId, 'BCHATID' => $chatId, 'BTEXT' => self::TEXT, 'BDIRECT' => 'IN', 'BSTATUS' => 'complete', 'BUNIXTIMES' => time()]);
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

    /** As while a backup is played back. */
    private function withoutForeignKeys(\Closure $write): void
    {
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $write();
        } finally {
            $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }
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
