<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\PruneRunsCommand;
use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Run;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\DeletedChatApprovals;
use App\Repository\GuestChatHandoverRepository;
use App\Repository\LeftoverChatRows;
use App\Repository\RunRepository;
use App\Repository\RunStepRepository;
use App\Service\Chat\Erasure\ChatDesktopJobEraser;
use App\Service\Chat\Erasure\ChatLeftovers;
use App\Service\Chat\Erasure\ChatSummaryEraser;
use App\Service\Chat\Erasure\ChatWidgetSessionEraser;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunEvents;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Loop\ChatRunTraces;
use App\Service\Chat\Loop\LeftoverChatRuns;
use App\Service\Digest\MessageDigestMaintenance;
use App\Service\Run\RunIds;
use App\Service\Run\RunKeyRemoval;
use App\Service\Run\RunKeys;
use App\Service\Run\RunKeyspace;
use App\Service\Run\RunStoreUnavailable;
use App\Tests\Trait\CreatesTestEntities;
use App\Tests\Trait\InterceptsSqlTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

/**
 * What the nightly job deletes cannot be brought back: a run of a chat that
 * exists must stay, whatever else is true. The rows are real and are rolled
 * back after each test.
 */
final class PruneRunsCommandTest extends KernelTestCase
{
    use CreatesTestEntities;
    use InterceptsSqlTrait;

    private const DAY = LeftoverChatRuns::MIN_AGE_SECONDS;

    private const STATUSES = [Run::STATUS_QUEUED, Run::STATUS_RUNNING, Run::STATUS_WAITING, ...Run::TERMINAL];

    private Connection $db;
    private User $owner;

    /** @var list<string> */
    private array $runIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->owner = $this->createUser('run-prune');
    }

    protected function tearDown(): void
    {
        $removal = new RunKeyRemoval(static::getContainer()->get(RunKeys::class), RunKeyspace::runs());
        foreach ($this->runIds as $runId) {
            $removal->delete($runId);
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{\Closure(Chat): mixed}>
     */
    public static function existingChats(): iterable
    {
        yield 'a plain chat' => [static fn (Chat $chat): mixed => null];
        yield 'an archived chat' => [static fn (Chat $chat): mixed => $chat->setArchived(true)];
        yield 'a chat shared by link' => [static fn (Chat $chat): mixed => $chat->setIsPublic(true)->setShareToken(bin2hex(random_bytes(8)))];
        yield 'a project chat' => [static fn (Chat $chat): mixed => $chat->setProjectId(987_654)];
        yield 'a widget chat' => [static fn (Chat $chat): mixed => $chat->setSource('widget')];
        yield 'a guest chat' => [static fn (Chat $chat): mixed => $chat->setSource('guest')];
    }

    /**
     * @param \Closure(Chat): mixed $kind
     */
    #[DataProvider('existingChats')]
    public function testTheRunsOfAnExistingChatStay(\Closure $kind): void
    {
        $chat = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Kept');
        $kind($chat);
        $this->persistEntity($chat);
        $runIds = $this->runInEveryStatus((int) $chat->getId());
        $this->chat();

        $this->prune();

        self::assertSame($runIds, $this->existing($runIds));
    }

    public function testTheRunsOfAGuestChatStayWhenItsPersonSignsIn(): void
    {
        $guest = $this->createUser('run-prune-guest');
        $chat = $this->persistEntity((new Chat())->setUserId((int) $guest->getId())->setSource('guest'));
        $runIds = $this->runInEveryStatus((int) $chat->getId());
        self::assertTrue(static::getContainer()->get(GuestChatHandoverRepository::class)->handOver((int) $chat->getId(), (int) $guest->getId(), (int) $this->owner->getId()));
        $this->chat();

        $this->prune();

        self::assertSame($runIds, $this->existing($runIds));
    }

    /** The conditions stand in the deletion itself: naming a run is not enough, however wide the limits are. */
    public function testTheDeletionRefusesARunOfAnExistingChat(): void
    {
        $chatId = $this->chat();
        $runIds = [$this->chatRun($chatId), $this->chatRun($this->deletedChat(), kind: Run::KIND_RESEARCH), $this->chatRun(null)];
        $rowIds = array_map(fn (string $uuid): int => (int) $this->runs()->findOneByUuid($uuid)?->getId(), $runIds);

        self::assertSame([], $this->runs()->deleteLeftovers($rowIds, \PHP_INT_MAX, \PHP_INT_MAX));
        self::assertSame($runIds, $this->existing($runIds));
    }

    public function testOnlyAnOldChatRunOfADeletedChatGoes(): void
    {
        $deleted = $this->deletedChat();
        $leftover = $this->chatRun($deleted);
        $kept = [
            'an assistant run' => $this->chatRun($deleted, kind: Run::KIND_ASSISTANT),
            'a research run' => $this->chatRun($deleted, kind: Run::KIND_RESEARCH),
            'no chat' => $this->chatRun(null),
            'chat 0' => $this->chatRun(0),
            'younger than a day' => $this->chatRun($deleted, age: self::DAY - 120),
            'newer than every chat' => $this->chatRun($this->chats()->highestId() + 1),
        ];

        $this->prune();

        self::assertSame([], $this->existing([$leftover]));
        self::assertSame($kept, array_filter($kept, fn (string $runId): bool => [] !== $this->existing([$runId])));
    }

    /**
     * A backup is being played back: `BRUNS` is there, `BCHATS` is not, or
     * not all of it. Loaded in order, the highest chat protects the runs alone.
     * A tool that loads a table in pieces leaves gaps below it; there the
     * messages that still name the chat do.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function halfLoaded(): iterable
    {
        yield 'no chat yet' => ['1 = 1', false];
        yield 'the first half' => ['BID > :middle', false];
        yield 'the first and the last piece' => ['BID = :middle', true];
    }

    #[DataProvider('halfLoaded')]
    public function testNothingGoesWhileABackupIsPlayedBack(string $missing, bool $messages): void
    {
        $chats = [$this->chat(), $this->chat(), $this->chat(), $this->chat()];
        $runIds = array_map($this->chatRun(...), $chats);
        foreach ($messages ? $chats : [] as $chatId) {
            $this->message($chatId);
        }
        $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $this->db->executeStatement('DELETE FROM BCHATS WHERE '.$missing, str_contains($missing, ':') ? ['middle' => $chats[1]] : []);
        } finally {
            $this->db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }

        $this->prune();

        self::assertSame($runIds, $this->existing($runIds));
    }

    public function testALeftoverGoesWithAllItLeft(): void
    {
        $deleted = $this->deletedChat();
        $chatId = $this->chat();
        $this->message($chatId);
        $this->db->insert('BUSELOG', ['BUSERID' => $this->owner->getId(), 'BUNIXTIMES' => time(), 'BACTION' => 'MESSAGES', 'BPROVIDER' => 'test', 'BMODEL' => 'test', 'BTOKENS' => 7, 'BCOST' => 0.5, 'BERROR' => '', 'BMETADATA' => '{}']);
        $leftover = $this->chatRun($deleted, Run::STATUS_WAITING);
        $other = $this->chatRun($chatId, Run::STATUS_WAITING);
        $open = $this->approval($leftover);
        $decided = $this->approval($leftover);
        $decided->setArgs(['to' => 'anna@example.com']);
        $decided->markRejected((int) $this->owner->getId());
        $otherOpen = $this->approval($other);
        $this->em->flush();
        $untouched = $this->checksums();

        self::assertLines(['chat runs: 1', 'steps of these runs: 1', 'approvals, emptied: 2', 'desktop jobs: 0'], $this->prune());

        self::assertSame([$other], $this->existing([$leftover, $other]));
        self::assertSame([0, 1], [$this->stepsOf($leftover), $this->stepsOf($other)]);
        self::assertNull($this->store()->load($leftover), 'The checkpoint holds the whole conversation.');
        self::assertNotNull($this->store()->load($other));
        $this->em->refresh($open);
        $this->em->refresh($decided);
        $this->em->refresh($otherOpen);
        self::assertSame([Approval::STATUS_EXPIRED, Approval::STATUS_PENDING], [$open->getStatus(), $otherOpen->getStatus()]);
        self::assertSame([Approval::STATUS_REJECTED, null], [$decided->getStatus(), $decided->getArgs()]);
        self::assertSame($untouched, $this->checksums(), 'Messages, chats and costs are not touched.');

        self::assertLines(['chat runs: 0', 'approvals, emptied: 0'], $this->prune());
        self::assertSame([$other], $this->existing([$leftover, $other]));
    }

    public function testTheRowsGoAlsoWhileRedisIsAway(): void
    {
        $runIds = [$this->chatRun($deleted = $this->deletedChat()), $this->chatRun($deleted)];
        $away = $this->createStub(RunKeys::class);
        $away->method('set')->willThrowException(new RunStoreUnavailable());
        $container = static::getContainer();
        $traces = new ChatRunTraces($container->get(ChatRunApprovals::class), new ChatRunStore($away, $container->get(ClockInterface::class)), new NullLogger());
        $approval = $this->approval($runIds[0]);

        $deleted = $this->leftoverRuns(0, $traces)->delete(10);

        self::assertSame(['runs' => 2, 'steps' => 2, 'approvals' => 1], $deleted);
        self::assertSame([], $this->existing($runIds));
        $this->em->refresh($approval);
        self::assertSame(Approval::STATUS_EXPIRED, $approval->getStatus());
    }

    public function testANightTakesNoMoreThanItsLimit(): void
    {
        $deleted = $this->deletedChat();
        $runIds = [$this->chatRun($deleted), $this->chatRun($deleted), $this->chatRun($deleted)];
        $leftovers = $this->leftoverRuns();

        self::assertSame(['runs' => 2, 'steps' => 2, 'approvals' => 0], $leftovers->delete(2));
        self::assertSame([$runIds[2]], $this->existing($runIds), 'The oldest go first.');
        self::assertSame(['runs' => 1, 'steps' => 1, 'approvals' => 0], $leftovers->delete(2));
    }

    public function testMoreThanOnePageGoes(): void
    {
        $deleted = $this->deletedChat();
        $this->db->executeStatement(
            "INSERT INTO BRUNS (BUUID, BKIND, BUSERID, BCHATID, BORIGIN, BSTATUS, BJOB, BSTEPS, BCOSTMICRO, BCREATED)
             SELECT CONCAT('01', LPAD(seq, 24, '0')), 'chat', :user, :chat, 'chat', 'completed', '', 0, 0, 1 FROM seq_1_to_".(LeftoverChatRuns::PAGE_SIZE * 2 + 1),
            ['user' => $this->owner->getId(), 'chat' => $deleted],
        );

        self::assertLines(['chat runs: '.(LeftoverChatRuns::PAGE_SIZE * 2 + 1)], $this->prune());
    }

    public function testADryRunCountsAndDeletesNothing(): void
    {
        $runIds = [$this->chatRun($deleted = $this->deletedChat()), $this->chatRun($deleted), $this->chatRun($this->chat())];
        $this->chat();
        array_map($this->approval(...), $runIds);

        self::assertLines([sprintf('about %d of each kind per night', PruneRunsCommand::MAX_PER_NIGHT), 'chat runs: 2', 'approvals, emptied: 2', 'desktop jobs: 0', 'message digests: 0', 'conversation summaries: 0', 'widget sessions, emptied: 0'], $this->prune(['--dry-run' => true]));
        self::assertSame($runIds, $this->existing($runIds));
        self::assertNotNull($this->store()->load($runIds[0]));
    }

    public function testANightWithAFailureIsReportedAsFailed(): void
    {
        $runId = $this->chatRun($this->deletedChat());
        $this->refuseSqlOnce('/^SELECT t\.BCHATID, COUNT\(\*\) FROM BDESKTOPJOBS/');
        $tester = new CommandTester($this->command());

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertLines(['chat runs: 1', 'desktop jobs: failed, see the log', 'conversation summaries: 0'], $tester->getDisplay());
        self::assertSame([], $this->existing([$runId]));
    }

    /** A restore makes the tables anew. Asked again next to the deletion, because one can begin meanwhile. */
    public function testNothingGoesWhileTheTablesAreNew(): void
    {
        $runId = $this->chatRun($this->deletedChat());
        $aCentury = 100 * 366 * self::DAY;
        $tester = new CommandTester($this->command($aCentury));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Nothing is deleted until', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame(['runs' => 0, 'steps' => 0, 'approvals' => 0], $this->leftoverRuns($aCentury)->delete(10));
        self::assertSame([$runId], $this->existing([$runId]));
    }

    public function testTheInstalledCommandAsksForTheAgeOfTheTables(): void
    {
        self::assertNotNull(self::$kernel);
        self::assertSame('app:runs:prune', (new Application(self::$kernel))->find('app:runs:prune')->getName());
        self::assertSame($this->runs()->tablesAreOlderThan(86400), static::getContainer()->get(LeftoverChatRuns::class)->mayDelete());
    }

    /** With the highest chat read inside the deletion, every new chat would wait until it is committed. */
    public function testNobodyWaitsForTheDeletionToOpenAChat(): void
    {
        $runId = $this->chatRun($this->deletedChat());
        $rowId = (int) $this->runs()->findOneByUuid($runId)?->getId();
        self::assertSame([$runId], $this->runs()->deleteLeftovers([$rowId], $this->chats()->highestId(), time()));

        $somebody = DriverManager::getConnection($this->db->getParams());
        try {
            $somebody->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            $somebody->beginTransaction();
            self::assertSame(1, $somebody->insert('BCHATS', ['BUSERID' => 1, 'BCREATEDAT' => '2026-01-01', 'BUPDATEDAT' => '2026-01-01']));
        } finally {
            $somebody->rollBack();
            $somebody->close();
        }
    }

    /**
     * @param array<string, bool> $options
     */
    private function prune(array $options = []): string
    {
        $tester = new CommandTester($this->command());

        self::assertSame(Command::SUCCESS, $tester->execute($options), $tester->getDisplay());

        return $tester->getDisplay();
    }

    /** The database of the tests may be minutes old, so the age of its tables is not asked for unless a test does. */
    private function command(int $settledAfterSeconds = 0): PruneRunsCommand
    {
        $container = static::getContainer();

        return new PruneRunsCommand(
            new ChatLeftovers(
                $this->db,
                $this->leftoverRuns($settledAfterSeconds),
                $container->get(LeftoverChatRows::class),
                $container->get(DeletedChatApprovals::class),
                $container->get(ChatDesktopJobEraser::class),
                $container->get(ChatSummaryEraser::class),
                $container->get(ChatWidgetSessionEraser::class),
                $container->get(MessageDigestMaintenance::class),
                new NullLogger(),
            ),
            $container->get(LockFactory::class),
            new NullLogger(),
        );
    }

    private function leftoverRuns(int $settledAfterSeconds = 0, ?ChatRunTraces $traces = null): LeftoverChatRuns
    {
        $container = static::getContainer();

        return new LeftoverChatRuns($this->db, $this->chats(), $this->runs(), $this->steps(), $traces ?? $container->get(ChatRunTraces::class), $container->get(DeletedChatApprovals::class), $settledAfterSeconds);
    }

    /**
     * @param list<string> $lines
     */
    private static function assertLines(array $lines, string $output): void
    {
        foreach ($lines as $line) {
            self::assertMatchesRegularExpression('/'.preg_quote($line, '/').'\b/', $output);
        }
    }

    private function chat(): int
    {
        return (int) $this->persistEntity((new Chat())->setUserId((int) $this->owner->getId())->setTitle('Run prune'))->getId();
    }

    /** A chat that went without its runs, as before they went with it, and a newer one. */
    private function deletedChat(): int
    {
        $chatId = $this->chat();
        $this->db->executeStatement('DELETE FROM BCHATS WHERE BID = ?', [$chatId]);
        $this->chat();

        return $chatId;
    }

    private function message(int $chatId): void
    {
        $this->persistEntity((new Message())
            ->setUserId((int) $this->owner->getId())
            ->setChat($this->em->find(Chat::class, $chatId))
            ->setTrackingId(4711)
            ->setProviderIndex('WEB')
            ->setMessageType('WEB')
            ->setDirection('IN')
            ->setStatus('complete')
            ->setText('Hello'));
    }

    private function approval(string $runId): Approval
    {
        return $this->persistEntity(new Approval((int) $this->owner->getId(), ChatRunApprovals::requestedBy($runId), 'mail_send', 'write', time() + 3600));
    }

    /**
     * @return list<string>
     */
    private function runInEveryStatus(int $chatId): array
    {
        return array_map(fn (string $status): string => $this->chatRun($chatId, $status), self::STATUSES);
    }

    /** A run with its row, one step and its checkpoint in Redis. */
    private function chatRun(?int $chatId, string $status = Run::STATUS_COMPLETED, string $kind = Run::KIND_CHAT, int $age = self::DAY + 60): string
    {
        $created = time() - $age;
        $userId = (int) $this->owner->getId();
        $this->runIds[] = $runId = RunIds::newId(static::getContainer()->get(ClockInterface::class));
        $this->store()->runs()->open(new ChatRunState($runId, $userId, (int) $chatId, null, 'test', 'test', 'en', '', [], $created));
        $row = new Run($runId, $kind, $userId, ChatRunRecords::ORIGIN, 'What the person asked', $created);
        $row->setChatId($chatId);
        $row->progress($status, null, 1, 0, null, $created);
        $this->runs()->save($row);
        $this->steps()->record($runId, 1, ChatRunEvents::TOOL_RESULT, '{"tool":"web_search"}', $created * 1000);

        return $runId;
    }

    /**
     * @param list<string> $runIds
     *
     * @return list<string> those that have a row
     */
    private function existing(array $runIds): array
    {
        return array_values(array_filter($runIds, fn (string $runId): bool => false !== $this->db->fetchOne('SELECT 1 FROM BRUNS WHERE BUUID = ?', [$runId])));
    }

    private function stepsOf(string $runId): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM BRUNSTEPS WHERE BRUNID = ?', [$runId]);
    }

    /**
     * @return array<string, int|string>
     */
    private function checksums(): array
    {
        return $this->db->fetchAllKeyValue('CHECKSUM TABLE BCHATS, BMESSAGES, BUSELOG');
    }

    private function runs(): RunRepository
    {
        return static::getContainer()->get(RunRepository::class);
    }

    private function steps(): RunStepRepository
    {
        return static::getContainer()->get(RunStepRepository::class);
    }

    private function chats(): ChatRepository
    {
        return static::getContainer()->get(ChatRepository::class);
    }

    private function store(): ChatRunStore
    {
        return static::getContainer()->get(ChatRunStore::class);
    }
}
