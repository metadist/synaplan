<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\Model;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\MessageRepository;
use App\Service\Chat\Run\ChatRun;
use App\Service\Chat\Run\ChatRunBuffer;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Chat\Run\StreamFrameSink;
use App\Service\Chat\Shared\WaitingAnswers;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Chat\StuckChatReaper;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\Realtime\SseWriter;
use App\Service\Run\RedisRunKeys;
use App\Tests\Trait\SharedChatFixturesTrait;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;

/**
 * Two turns in one chat at the very same moment, and an answer that breaks
 * off. Each turn runs in a fiber, so a test can stop it at the worst place
 * and let the other one go on.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedTurnRaceTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;
    private ChatRunBuffer $noted;
    private int $track;

    /** @var array<string, Key> who holds which lock */
    private array $held = [];

    private bool $locksAreDown = false;

    /** Whoever gets the lock stops there, before looking whether the chat is free. */
    private bool $stopWithTheLock = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->track = random_int(1_000_000, 1_000_000_000);
        static::getContainer()->set(RedisRunKeys::class, new MemoryRunKeys(new MockClock()));
        static::getContainer()->set('lock.default.factory', new LockFactory($this->locks()));
        $this->noted = new ChatRunBuffer($this->memoryRedis());
        static::getContainer()->set(ChatRunService::class, new ChatRunService($this->noted, new NullLogger(), static::getContainer()->get(MessageRepository::class)));
        // An answer that is being written takes a while, so the other turn goes on meanwhile.
        $this->scriptTheModel(static function (): void {
            if (null !== \Fiber::getCurrent()) {
                \Fiber::suspend('writes');
            }
        });
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $this->shareChat($this->chat, $this->ben);
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testOfTwoInTheSameMomentOneIsAnsweredAndTheOtherWaits(): void
    {
        $this->stopWithTheLock = true;
        $one = $this->turn($this->ana, 'One');
        self::assertSame('has the lock', $one->start());
        $two = $this->turn($this->ben, 'Two');
        self::assertSame('stands before the lock', $two->start(), 'she has not looked yet, and he may not look before her');

        self::assertSame('writes', $one->resume());
        $this->stopWithTheLock = false;
        $two->resume();

        self::assertSame(['message_waiting'], $two->getReturn());
        self::assertSame(['One'], array_column($this->asked, 'text'));
        $one->resume();
        self::assertSame('complete', array_last($one->getReturn()));

        $this->answerWhoWaits();
        self::assertSame(['One', 'Two'], array_column($this->asked, 'text'));
        self::assertSame([['IN', 'One'], ['IN', 'Two'], ['OUT', 'Two metres.'], ['OUT', 'Two metres.']], $this->lines());
    }

    /** The worker takes the message that waited, and somebody writes in that moment. */
    public function testNobodySlipsInWhileAMessageGetsItsTurn(): void
    {
        $this->store('One', 'waiting');
        $this->stopWithTheLock = true;
        $worker = new \Fiber($this->answerWhoWaits(...));
        self::assertSame('has the lock', $worker->start());
        $two = $this->turn($this->ana, 'Two');
        self::assertSame('stands before the lock', $two->start());

        self::assertSame('writes', $worker->resume());
        $this->stopWithTheLock = false;
        $two->resume();

        self::assertSame(['message_waiting'], $two->getReturn());
        self::assertSame(['One'], array_column($this->asked, 'text'));
    }

    /** Two workers have a job for the same chat. */
    public function testTwoWorkersAnswerAMessageOnce(): void
    {
        $this->store('One', 'waiting');
        $this->stopWithTheLock = true;
        $first = new \Fiber($this->answerOne(...));
        self::assertSame('has the lock', $first->start());
        $second = new \Fiber($this->answerOne(...));
        self::assertSame('stands before the lock', $second->start());

        self::assertSame('writes', $first->resume());
        $this->stopWithTheLock = false;
        $second->resume();
        self::assertTrue($second->isTerminated());
        $first->resume();

        self::assertSame(['One'], array_column($this->asked, 'text'));
        self::assertSame([['IN', 'One'], ['OUT', 'Two metres.']], $this->lines());
    }

    /** A lock lasts 30 seconds. The answer is noted before anything is stored, so that is what counts then. */
    public function testALockThatRunsOutWhileATurnStillStoresItsMessageLetsNobodyIn(): void
    {
        $this->whenNoted = function (): void {
            $this->whenNoted = null;
            \Fiber::suspend('stores');
        };
        $one = $this->turn($this->ana, 'One');
        self::assertSame('stores', $one->start());
        self::assertSame([], $this->lines());
        $this->held = [];

        $two = $this->turn($this->ben, 'Two');
        $two->start();
        self::assertSame(['message_waiting'], $two->getReturn());

        self::assertSame('writes', $one->resume());
        $one->resume();
        $this->answerWhoWaits();
        self::assertSame(['One', 'Two'], array_column($this->asked, 'text'));
    }

    public function testWithoutLocksEverybodyIsStillAnsweredOnce(): void
    {
        $this->locksAreDown = true;
        $one = $this->turn($this->ana, 'One');
        self::assertSame('writes', $one->start());
        $two = $this->turn($this->ben, 'Two');
        $two->start();
        self::assertSame(['message_waiting'], $two->getReturn());
        $one->resume();
        $this->answerWhoWaits();

        self::assertSame(['One', 'Two'], array_column($this->asked, 'text'));
        self::assertSame(['complete', 'complete', 'complete', 'complete'], array_column($this->rows($this->chat), 'BSTATUS'));
    }

    /** A right that hangs on the project goes with it, also in the moment a turn stands before the lock. */
    public function testAChatThatLeavesItsProjectMeanwhileLetsNobodyElseWrite(): void
    {
        $this->stopWithTheLock = true;
        $one = $this->turn($this->ana, 'One');
        $one->start();
        $two = $this->turn($this->ben, 'Two');
        self::assertSame('stands before the lock', $two->start());
        $this->entityManager()->getConnection()->executeStatement('UPDATE BCHATS SET BPROJECTID = NULL WHERE BID = ?', [$this->chat->getId()]);
        $one->resume();
        $this->stopWithTheLock = false;
        $two->resume();

        self::assertSame(['error'], $two->getReturn());
        self::assertSame([['IN', 'One']], $this->lines());
    }

    // --- an answer that breaks off ---

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function whoComesNext(): iterable
    {
        yield 'somebody who writes' => [false];
        yield 'a message that waited' => [true];
    }

    /** The model would read the question of the dead one and answer both. */
    #[DataProvider('whoComesNext')]
    public function testTheNextAnswerLeavesAQuestionAloneWhoseAnswerBrokeOff(bool $waited): void
    {
        $dead = $this->store('Dead', 'processing');
        $this->note($dead, secondsAgo: ChatRunService::STALE_AFTER_SECONDS + 1);
        $next = $waited ? $this->store('Next', 'waiting') : null;

        if ($waited) {
            $this->answerWhoWaits();
        } else {
            $this->finish($this->turn($this->ana, 'Next'));
            $next = $this->entityManager()->getRepository(Message::class)->findOneBy(['chatId' => $this->chat->getId(), 'text' => 'Next']);
        }

        self::assertInstanceOf(Message::class, $next);
        self::assertSame(['Next'], array_column($this->asked, 'text'));
        self::assertSame(['unanswered', 'complete', 'complete'], array_column($this->rows($this->chat), 'BSTATUS'));
        $history = static::getContainer()->get(TurnHistoryLoader::class)->load($next, []);
        self::assertNotContains('Dead', array_map(static fn (Message $message): string => $message->getText(), $history));
    }

    /** A slow model says nothing for minutes. Nobody overtakes it, and its question stays as it is. */
    public function testAQuestionThatIsStillBeingAnsweredIsNotGivenUp(): void
    {
        $slow = $this->store('Slow', 'processing');
        $this->note($slow, secondsAgo: ChatRunService::STALE_AFTER_SECONDS - 30);

        self::assertSame(['message_waiting'], $this->finish($this->turn($this->ana, 'Next')));
        self::assertSame(['processing', 'waiting'], array_column($this->rows($this->chat), 'BSTATUS'));
    }

    /** The app of each person numbers their turns, so two people can have the same number. */
    public function testOnlyTheQuestionOfTheDeadAnswerIsGivenUp(): void
    {
        $dead = $this->store('Dead', 'processing');
        $other = $this->store('Hers', 'processing', $this->ana, $dead->getTrackingId());
        $answered = $this->store('Answered', 'complete');
        $this->note($dead, secondsAgo: ChatRunService::STALE_AFTER_SECONDS + 1);

        $this->finish($this->turn($this->ana, 'Next'));

        self::assertSame(['unanswered', 'processing', 'complete'], \array_slice(array_column($this->rows($this->chat), 'BSTATUS'), 0, 3));
        self::assertSame(3, \count(array_unique([$dead->getId(), $other->getId(), $answered->getId()])));
    }

    /** The scheduler counts from when a message was written, and this one waited longer than that for its turn. */
    public function testAQuestionThatWaitedLongIsNotTakenForAStuckOneWhileItIsAnswered(): void
    {
        $this->store('Next', 'waiting', secondsAgo: StuckChatReaper::MESSAGE_TTL_SECONDS + 600);
        $worker = new \Fiber($this->answerWhoWaits(...));
        self::assertSame('writes', $worker->start());

        self::assertSame(0, static::getContainer()->get(StuckChatReaper::class)->reap()['messages']);
        self::assertSame(['processing'], array_column($this->rows($this->chat), 'BSTATUS'));

        $worker->resume();
        self::assertSame(['complete', 'complete'], array_column($this->rows($this->chat), 'BSTATUS'));
    }

    public function testAStuckQuestionIsNotAnsweredWithTheNextOneWhereSeveralPeopleWrite(): void
    {
        $alone = $this->newChat($this->ana, $this->kitchen);
        $old = StuckChatReaper::MESSAGE_TTL_SECONDS + 600;
        $this->store('Dead', 'processing', secondsAgo: $old);
        $this->said($alone, 'Mine', $this->ana, secondsAgo: $old)->setStatus('processing');
        $this->entityManager()->flush();

        static::getContainer()->get(StuckChatReaper::class)->reap();

        self::assertSame(['unanswered'], array_column($this->rows($this->chat), 'BSTATUS'));
        self::assertSame(['failed'], array_column($this->rows($alone), 'BSTATUS'), 'in a chat of one person it fails as every stuck turn does');
    }

    /** Nobody watches the turn of a message that waited, so the reason has to stand in the chat. */
    public function testAModelThatFailsWithoutAStreamTellsThePersonWhoWaited(): void
    {
        $model = (new Model())->setService('test')->setName('Slow maker')->setTag('chat')->setProviderId('slow-maker')
            ->setJson(['features' => [], 'supportsStreaming' => false]);
        $this->entityManager()->persist($model);
        $this->entityManager()->flush();
        $busy = $this->store('Busy', 'processing', $this->ana);
        $run = $this->note($busy);
        self::assertSame(['message_waiting'], $this->finish($this->turn($this->ben, 'Next', (string) $model->getId())));
        $busy->setStatus('complete');
        $this->entityManager()->flush();
        $this->noted->save($run->markTerminal(ChatRun::STATUS_COMPLETE));

        $this->answerWhoWaits();

        $rows = $this->rows($this->chat);
        self::assertSame(['complete', 'failed', 'complete'], array_column($rows, 'BSTATUS'));
        self::assertSame(['OUT', $this->ben->getId()], [$rows[2]['BDIRECT'], $rows[2]['BAUTHORID']]);
        self::assertNotSame('', trim($rows[2]['BTEXT']));
        self::assertStringNotContainsString('provider is away', $rows[2]['BTEXT']);
    }

    /**
     * @return \Fiber<mixed, mixed, list<string>, string> returns what the stream said
     */
    private function turn(User $person, string $text, ?string $modelId = null): \Fiber
    {
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'de'),
            chatId: (string) $this->chat->getId(),
            trackId: (string) ++$this->track,
            input: new StreamUserInput($text, asksAi: true),
            options: new StreamTurnOptions(modelId: $modelId),
        );

        return new \Fiber(static function () use ($turn): array {
            $sink = new class implements StreamFrameSink {
                public string $frames = '';

                public function write(string $bytes): void
                {
                    $this->frames .= $bytes;
                }
            };
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true, sink: $sink));

            return array_column(self::events($sink->frames), 'status');
        });
    }

    /**
     * @param \Fiber<mixed, mixed, list<string>, string> $turn
     *
     * @return list<string>
     */
    private function finish(\Fiber $turn): array
    {
        $turn->start();
        while (!$turn->isTerminated()) {
            $turn->resume();
        }

        return $turn->getReturn();
    }

    private function answerOne(): void
    {
        static::getContainer()->get(WaitingAnswers::class)->answerNext((int) $this->chat->getId());
    }

    private function answerWhoWaits(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            if (null === static::getContainer()->get(WaitingAnswers::class)->answerNext((int) $this->chat->getId())) {
                return;
            }
        }
        self::fail('Somebody waits for ever.');
    }

    private function store(string $text, string $status, ?User $person = null, ?int $track = null, int $secondsAgo = 60): Message
    {
        $message = $this->said($this->chat, $text, $person ?? $this->ben, secondsAgo: $secondsAgo, track: $track)->setStatus($status);
        $this->entityManager()->flush();

        return $message;
    }

    /** The answer to this question was being written then, and nothing was heard of it since. */
    private function note(Message $question, int $secondsAgo = 0): ChatRun
    {
        $run = ChatRun::fromArray([
            'runId' => uniqid('run-'),
            'ownerKey' => ChatRunService::ownerKeyForUser(Message::personOf($question)),
            'chatId' => $this->chat->getId(),
            'trackId' => (string) $question->getTrackingId(),
            'updated' => time() - $secondsAgo,
        ]);
        $this->noted->save($run);

        return $run;
    }

    /** @return list<array{0: string, 1: string}> */
    private function lines(): array
    {
        return array_map(static fn (array $row): array => [$row['BDIRECT'], $row['BTEXT']], $this->rows($this->chat));
    }

    private function locks(): PersistingStoreInterface
    {
        $locks = $this->createStub(PersistingStoreInterface::class);
        $locks->method('save')->willReturnCallback(function (Key $key): void {
            if ($this->locksAreDown) {
                throw new LockStorageException('The locks are down');
            }
            if (!str_starts_with((string) $key, 'chat-turns-')) {
                return;
            }
            if ($key !== ($this->held[(string) $key] ?? $key)) {
                \Fiber::suspend('stands before the lock');
                throw new LockConflictedException();
            }
            $this->held[(string) $key] = $key;
            if ($this->stopWithTheLock) {
                \Fiber::suspend('has the lock');
            }
        });
        $locks->method('delete')->willReturnCallback(function (Key $key): void {
            if ($key === ($this->held[(string) $key] ?? null)) {
                unset($this->held[(string) $key]);
            }
        });

        return $locks;
    }
}
