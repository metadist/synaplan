<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Shared;

use App\Command\ReapStuckChatCommand;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\Project;
use App\Entity\Run;
use App\Entity\SearchResult;
use App\Entity\User;
use App\Message\AnswerWaitingMessagesCommand;
use App\Message\PublishChatActivity;
use App\MessageHandler\AnswerWaitingMessagesCommandHandler;
use App\Repository\ConfigRepository;
use App\Repository\MessageRepository;
use App\Repository\RunRepository;
use App\Repository\SearchResultRepository;
use App\Repository\SharedChatRepository;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Chat\Loop\ChatLoopTurn;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Loop\ChatRunRecords;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ChatRunStore;
use App\Service\Chat\Run\ChatRun;
use App\Service\Chat\Run\ChatRunBuffer;
use App\Service\Chat\Run\ChatRunService;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\Shared\WaitingTurn;
use App\Service\Chat\Stream\AnswerCutOff;
use App\Service\Chat\Stream\CancelledTurns;
use App\Service\Chat\Stream\ChatStreamOrchestrator;
use App\Service\Chat\Stream\StreamAgain;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamQuote;
use App\Service\Chat\Stream\StreamRequestRejected;
use App\Service\Chat\Stream\StreamSavedContext;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Chat\StuckChatReaper;
use App\Service\Iam\ConversationCopyService;
use App\Service\Iam\UserDeletionService;
use App\Service\Infrastructure\RedisService;
use App\Service\Message\AgainHandler;
use App\Service\Message\MessageApiFormatter;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\Moderation\ReportSnapshot;
use App\Service\Project\Board\ProjectBoardExchange;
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
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * One answer after the other in a chat several people write in (§0 #37).
 *
 * A message that arrives while another answer is being written is stored and
 * seen at once, and waits. Its answer starts when the other one is done, and
 * knows it then. A chat one person writes in has no queue.
 */
#[AllowMockObjectsWithoutExpectations]
final class SharedTurnQueueTest extends KernelTestCase
{
    use SharedChatFixturesTrait;

    private User $ana;
    private User $ben;
    private Project $kitchen;
    private Chat $chat;
    private ChatRunService $running;
    private int $track;

    /** How many of the queued jobs a worker already took. */
    private int $worked = 0;

    /** @var list<\Closure(Message): void> what happens while the next answers are being written, one entry for each */
    private array $during = [];

    /** Happens once, the next time somebody has to wait until a chat is unlocked. */
    private ?\Closure $whileLocked = null;

    protected function setUp(): void
    {
        self::bootKernel();
        // A stopped number stays stopped for half an hour, in the next test too.
        $this->track = random_int(1_000_000, 1_000_000_000);
        static::getContainer()->set(RedisRunKeys::class, new MemoryRunKeys(new MockClock()));
        static::getContainer()->set('lock.default.factory', new LockFactory($this->locks()));
        $this->running = $this->rememberRunningAnswers();
        $this->scriptTheModel(function (Message $message): void {
            $next = array_shift($this->during);
            if (null !== $next) {
                $next($message);
            }
        });
        $this->switchSharing();
        $this->ana = $this->newPerson('Ana Keller');
        $this->ben = $this->newPerson('Ben Maler');
        $this->kitchen = $this->newProject($this->ana);
        $this->chat = $this->newChat($this->ana, $this->kitchen);
        $this->shareChat($this->chat, $this->ben);
    }

    // --- one after the other ---

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function whoWritesNext(): iterable
    {
        yield 'somebody else' => [false];
        yield 'the same person' => [true];
    }

    #[DataProvider('whoWritesNext')]
    public function testTwoAtOnceAreAnsweredOneAfterTheOther(bool $samePerson): void
    {
        [$ana, $next] = [(int) $this->ana->getId(), $samePerson ? $this->ana : $this->ben];
        $second = [];
        $this->during[] = function () use ($next, &$second): void {
            $second = $this->say($next, 'And how high?');
        };

        $first = $this->say($this->ana, 'How wide is the niche?');

        self::assertSame('complete', end($first)['status']);
        self::assertSame([
            ['IN', $ana, 'complete', 'How wide is the niche?'],
            ['IN', (int) $next->getId(), 'waiting', 'And how high?'],
            ['OUT', $ana, 'complete', 'Two metres.'],
        ], $this->chatRows(), 'both messages are in the chat at once, and one of them waits');
        self::assertSame([[
            'status' => 'message_waiting',
            'messageId' => $this->idOf('And how high?'),
            'chatId' => (int) $this->chat->getId(),
            'trackId' => (string) $this->track,
        ]], $second);
        self::assertCount(1, $this->asked, 'one answer at a time');

        $this->work();

        self::assertSame([$ana, (int) $next->getId()], array_column($this->asked, 'person'));
        self::assertSame([
            ['IN', $ana, 'complete', 'How wide is the niche?'],
            ['IN', (int) $next->getId(), 'complete', 'And how high?'],
            ['OUT', $ana, 'complete', 'Two metres.'],
            ['OUT', (int) $next->getId(), 'complete', 'Two metres.'],
        ], $this->chatRows());
        self::assertNull($this->kept('And how high?'), 'what was kept for the turn is gone with it');
    }

    public function testNobodyOvertakes(): void
    {
        $this->during[] = function (): void {
            $this->say($this->ben, 'Two');
            $this->say($this->ana, 'Three');
        };
        $this->say($this->ana, 'One');

        $four = $this->say($this->ben, 'Four');

        self::assertSame(['message_waiting'], array_column($four, 'status'), 'nobody writes an answer now, but two were there before');
        $this->work();
        self::assertSame(['One', 'Two', 'Three', 'Four'], array_column($this->asked, 'text'));
    }

    public function testAJobComesBackLaterWhileAnotherAnswerIsWritten(): void
    {
        $busy = $this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ana->getId()), (int) $this->chat->getId(), '1');
        self::assertNotNull($busy);
        $this->say($this->ben, 'And how high?');
        self::assertGreaterThan(0, $this->delayOf(0));

        $this->workOnce();

        self::assertSame([], $this->asked);
        self::assertSame('waiting', $this->statusOf('And how high?'));
        self::assertCount(2, $this->queued(), 'it asks again');
        self::assertGreaterThan(0, $this->delayOf(1), 'but not at once');

        $busy->finish(ChatRun::STATUS_COMPLETE);
        $this->work();
        self::assertSame(['And how high?'], array_column($this->asked, 'text'));
    }

    /** Two jobs for one message: one of them answers it. */
    public function testOnlyOneWorkerTakesAMessage(): void
    {
        $waiting = $this->waits($this->ben, 'And how high?');
        $rows = static::getContainer()->get(SharedChatRepository::class);

        self::assertTrue($rows->endWaiting((int) $waiting->getId(), 'processing'));
        self::assertFalse($rows->endWaiting((int) $waiting->getId(), 'processing'));

        $this->work();
        self::assertSame([], $this->asked);
    }

    public function testAChatOfOnePersonHasNoQueue(): void
    {
        $alone = $this->newChat($this->ana, $this->kitchen);
        $second = [];
        $this->during[] = function () use ($alone, &$second): void {
            $second = $this->say($this->ana, 'Two', $alone);
        };

        $this->say($this->ana, 'One', $alone);

        self::assertSame('complete', end($second)['status'] ?? null);
        self::assertSame(['One', 'Two'], array_column($this->asked, 'text'));
        self::assertSame(['complete', 'complete', 'complete', 'complete'], array_column($this->rows($alone), 'BSTATUS'));
        self::assertSame([], $this->queued());
        self::assertSame([], array_filter($this->jobs(PublishChatActivity::class), static fn (object $job): bool => $job instanceof PublishChatActivity && 'IN' === $job->getDirection()));
    }

    /** Without the record of running answers nobody can tell that one is being written, so nobody is kept waiting. */
    public function testWithoutTheRecordOfRunningAnswersNobodyWaits(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        static::getContainer()->set(ChatRunService::class, new ChatRunService(
            new ChatRunBuffer($this->createStub(RedisService::class)),
            new NullLogger(),
            static::getContainer()->get(MessageRepository::class),
        ));
        $ben = $this->entityManager()->find(User::class, $this->ben->getId());
        $ana = $this->entityManager()->find(User::class, $this->ana->getId());
        self::assertNotNull($ana);
        self::assertNotNull($ben);
        $this->scriptTheModel(function (Message $message): void {
            $next = array_shift($this->during);
            if (null !== $next) {
                $next($message);
            }
        });
        $this->during[] = function () use ($ben): void {
            $this->say($ben, 'Two');
        };

        $this->say($ana, 'One');

        self::assertSame(['One', 'Two'], array_column($this->asked, 'text'));
        self::assertSame(['complete', 'complete', 'complete', 'complete'], array_column($this->rows($this->chat), 'BSTATUS'));
    }

    // --- what counts as an answer that is being written ---

    /**
     * @return iterable<string, array{0: \Closure(ChatRunState): void, 1: bool}>
     */
    public static function runsOfTheChat(): iterable
    {
        yield 'one that works' => [static function (ChatRunState $run): void {
        }, true];
        yield 'one that waits for its film' => [static fn (ChatRunState $run) => $run->waitForMedia(), true];
        yield 'one that waits for a go' => [static fn (ChatRunState $run) => $run->waitForApproval(), false];
        yield 'one that asked its person' => [static fn (ChatRunState $run) => $run->waitForQuestion(), false];
        yield 'one that is done' => [static fn (ChatRunState $run) => $run->finish(ChatRunEnd::Finished, 'Done.'), false];
    }

    /**
     * An answer that goes on in the background holds the others up, and one
     * that waits for its person does not.
     *
     * @param \Closure(ChatRunState): void $state
     */
    #[DataProvider('runsOfTheChat')]
    public function testARunInTheBackgroundHoldsTheNextAnswerUpWhileItWorks(\Closure $state, bool $waits): void
    {
        $cem = $this->newPerson('Cem Usta');
        $this->shareChat($this->chat, $cem);
        foreach ([$this->ana, $this->ben, $cem] as $at => $person) {
            $run = $this->runOf($person);
            $state($run);
            static::getContainer()->get(ChatRunRecords::class)->sync($run);

            $events = $this->say($this->ben, 'Next '.$at);

            self::assertSame($waits, \in_array('message_waiting', array_column($events, 'status'), true), (string) $person->getDisplayName());
            // The next person starts from a chat nobody is at work in.
            $run->finish(ChatRunEnd::Finished, 'Done.');
            static::getContainer()->get(ChatRunRecords::class)->sync($run);
            $this->work();
        }
        self::assertSame(['Next 0', 'Next 1', 'Next 2'], array_column($this->asked, 'text'));
    }

    public function testNothingElseHoldsAnAnswerUp(): void
    {
        $lost = $this->runOf($this->ana);
        static::getContainer()->get(ChatRunStore::class)->runs()->forget($lost->runId);
        $research = new Run('01JD6Q3Z8Y9X7W6V5T4S300009', Run::KIND_RESEARCH, (int) $this->ana->getId(), 'web', 'job', time());
        $research->setChatId((int) $this->chat->getId());
        $research->progress(Run::STATUS_RUNNING, null, 1, 0, null, time());
        static::getContainer()->get(RunRepository::class)->save($research);
        $elsewhere = $this->newChat($this->ana, $this->kitchen);
        $this->runOf($this->ana, $elsewhere);
        self::assertNotNull($this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ana->getId()), (int) $elsewhere->getId(), '1'));

        $events = $this->say($this->ben, 'And how high?');

        self::assertSame('complete', end($events)['status']);
    }

    /** "Continue" writes on in an answer that stands in the chat. It cannot wait: by then the chat has gone on. */
    public function testContinueIsRefusedWhileAnotherAnswerIsWritten(): void
    {
        $this->said($this->chat, 'How wide is the niche?', $this->ben, track: 5150);
        $answer = $this->said($this->chat, 'Two', $this->ben, 'OUT', 50, 5150);
        AnswerCutOff::record($answer, 'length');
        $this->entityManager()->flush();
        $busy = $this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ana->getId()), (int) $this->chat->getId(), '1');
        self::assertNotNull($busy);

        $refused = $this->say($this->ben, '', continue: (string) $answer->getId());

        self::assertSame(['error'], array_column($refused, 'status'));
        self::assertNotSame('', $refused[0]['error'] ?? '');
        self::assertCount(2, $this->rows($this->chat));

        $busy->finish(ChatRun::STATUS_COMPLETE);
        $events = $this->say($this->ben, '', continue: (string) $answer->getId());
        self::assertSame('complete', end($events)['status']);
    }

    /** The older route to repeat an answer asks the model itself, and it has no place in the line. */
    public function testTheOlderWayToRepeatIsRefusedWhileAnotherAnswerIsWritten(): void
    {
        $question = $this->said($this->chat, 'How wide is the niche?');
        $repeat = fn (): array => static::getContainer()->get(AgainHandler::class)->processAgainRequest($this->ana, ['originalMessageId' => $question->getId()]);
        $busy = $this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ben->getId()), (int) $this->chat->getId(), '1');
        self::assertNotNull($busy);

        try {
            $repeat();
            self::fail('A second answer began in the chat.');
        } catch (\RuntimeException $refused) {
            self::assertSame('Another answer is being written in this chat', $refused->getMessage());
        }
        self::assertCount(1, $this->rows($this->chat));

        $busy->finish(ChatRun::STATUS_COMPLETE);
        self::assertTrue($repeat()['success']);
    }

    // --- the answer that waited ---

    public function testAWaitingMessageIsAnsweredWithWhatItsPersonChose(): void
    {
        $answer = $this->said($this->chat, 'Two metres.', $this->ben, 'OUT');
        $turn = fn (): array => $this->say(
            $this->ben,
            'And how high?',
            fileIds: [$this->fileOf($this->ben, 'offer.txt')],
            options: new StreamTurnOptions(
                reasoning: true,
                reasoningEffort: 'high',
                webSearch: true,
                savedContext: new StreamSavedContext(disableMemories: true, disableKnowledge: true),
                modelId: '17',
                again: new StreamAgain((int) $answer->getId()),
                fixedTaskPromptTopic: 'mediamaker',
            ),
            quote: new StreamQuote('Two metres.', (int) $answer->getId()),
        );
        $files = [];
        $this->during = array_fill(0, 2, static function (Message $message) use (&$files): void {
            $files[] = array_map(static fn (File $attached): string => $attached->getFileName(), $message->getFiles()->toArray());
        });

        $turn();
        $busy = $this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ana->getId()), (int) $this->chat->getId(), '1');
        self::assertNotNull($busy);
        self::assertContains('message_waiting', array_column($turn(), 'status'));
        $busy->finish(ChatRun::STATUS_COMPLETE);
        $this->work();

        self::assertCount(2, $this->asked);
        [$direct, $waited] = array_column($this->asked, 'options');
        self::assertTrue($waited[ChatLoopTurn::UNFOLLOWED] ?? false, 'the worker does not sit and watch a run that goes on in the background');
        self::assertArrayNotHasKey(ChatLoopTurn::UNFOLLOWED, $direct);
        foreach (['perf_timer', 'track_id', ChatLoopTurn::UNFOLLOWED] as $own) {
            unset($direct[$own], $waited[$own]);
        }
        self::assertSame(17, $waited['model_id'] ?? null);
        self::assertSame('Two metres.', $waited['quoted_text'] ?? null);
        self::assertEquals($direct, $waited);
        self::assertSame([['offer.txt'], ['offer.txt']], $files);
        self::assertSame('DE', $waited['client_country'] ?? null);
    }

    /** The page that asked may be closed long before the answer is there, so the worker records the version. */
    public function testAnAnswerAskedForAgainReplacesTheOneBeforeWithoutThePage(): void
    {
        $question = $this->said($this->chat, 'How wide is the niche?', $this->ben, track: 41);
        $before = $this->said($this->chat, 'One metre.', $this->ben, 'OUT', track: 41);
        $others = $this->said($this->chat, 'I ask the joiner.', $this->ana, track: 42);
        $this->during[] = fn () => $this->say($this->ben, 'How wide is the niche?', options: new StreamTurnOptions(again: new StreamAgain((int) $before->getId(), false)));
        $this->say($this->ana, 'And the door?');

        $this->work();

        $shown = $this->shown();
        self::assertSame([(int) $question->getId()], array_keys($shown, 'How wide is the niche?', true), 'the question stands there once');
        self::assertNotContains('One metre.', $shown);
        self::assertArrayHasKey((int) $others->getId(), $shown);
        self::assertCount(2, array_keys($shown, 'Two metres.', true), 'the answer to her and the new one to him');
    }

    public function testAnEditThatWaitedReplacesTheEarlierWording(): void
    {
        $before = $this->said($this->chat, 'How wide is the niche?', $this->ben, track: 41);
        $this->said($this->chat, 'One metre.', $this->ben, 'OUT', track: 41);
        $this->said($this->chat, 'I ask the joiner.', $this->ana, track: 42);
        $this->during[] = fn () => $this->say(
            $this->ben,
            'How wide is the niche with the door?',
            options: new StreamTurnOptions(reasoning: true, reasoningEffort: 'high', modelId: '17', ragGroupKey: 'Contracts'),
            editOf: (int) $before->getId(),
        );
        $this->say($this->ana, 'And the door?');

        $this->work();

        $asked = $this->asked[1]['options'];
        self::assertSame([17, true, 'high'], [$asked['override_model_id'] ?? null, $asked['reasoning'] ?? null, $asked['reasoning_effort'] ?? null]);
        self::assertNotSame('Contracts', $asked['rag_group_key'] ?? null, 'a chat in a project searches the folder of the project');

        self::assertSame(['I ask the joiner.', 'And the door?', 'How wide is the niche with the door?', 'Two metres.', 'Two metres.'], array_values($this->shown()));
    }

    public function testNobodyReplacesWhatSomebodyElseAskedByWaiting(): void
    {
        $question = $this->said($this->chat, 'How wide is the niche?', $this->ana, track: 41);
        $answer = $this->said($this->chat, 'One metre.', $this->ana, 'OUT', track: 41);
        $elsewhere = $this->said($this->newChat($this->ben, null), 'One metre.', $this->ben, 'OUT', track: 41);
        $this->during[] = function () use ($question, $answer, $elsewhere): void {
            $this->say($this->ben, 'Again hers', options: new StreamTurnOptions(again: new StreamAgain((int) $answer->getId(), false)));
            $this->say($this->ben, 'Again of another chat', options: new StreamTurnOptions(again: new StreamAgain((int) $elsewhere->getId(), false)));
            $this->say($this->ben, 'Her question', editOf: (int) $question->getId());
            $this->say($this->ben, 'Her answer', editOf: (int) $answer->getId());
        };
        $this->say($this->ana, 'And the door?');

        $this->work();

        self::assertCount(5, $this->asked, 'everybody is answered');
        self::assertSame(
            ['How wide is the niche?', 'One metre.', 'And the door?', 'Again hers', 'Again of another chat', 'Her question', 'Her answer'],
            \array_slice(array_values($this->shown()), 0, 7),
        );
    }

    public function testAnAnswerKnowsTheOneBeforeItAndNoneThatStillWaits(): void
    {
        $seen = [];
        $look = function (Message $message) use (&$seen): void {
            $seen[$message->getText()] = $this->known($message);
        };
        $this->during = [
            function (Message $message) use ($look): void {
                $this->say($this->ben, 'Two');
                $this->say($this->ana, 'Three');
                $look($message);
            },
            $look,
            $look,
        ];

        $this->say($this->ana, 'One');
        $this->work();

        self::assertSame([
            'One' => [],
            'Two' => ['Ana Keller: One', 'Two metres.'],
            // Stored as One, Two, Three, answer, answer: every answer stands behind its own question.
            'Three' => ['Ana Keller: One', 'Two metres.', 'Ben Maler: Two', 'Two metres.'],
        ], $seen);
    }

    /**
     * @return iterable<string, array{0: \Closure(self): void}>
     */
    public static function whatTakesTheAnswerAway(): iterable
    {
        yield 'the share is taken back' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, null)];
        yield 'the share is lowered' => [static fn (self $test) => $test->shareChat($test->chat, $test->ben, 'use')];
        yield 'writing together is switched off' => [static fn (self $test) => $test->switchSharing(writingTogether: false)];
        yield 'sharing is switched off' => [static fn (self $test) => $test->switchSharing(sharing: false)];
        yield 'the chat leaves the project' => [static function (self $test): void {
            $test->chat->setProjectId(null);
            $test->entityManager()->flush();
        }];
        yield 'the account is suspended' => [static function (self $test): void {
            $test->ben->setAccountStatus(User::ACCOUNT_STATUS_SUSPENDED);
            $test->entityManager()->flush();
        }];
    }

    /**
     * @param \Closure(self): void $change
     */
    #[DataProvider('whatTakesTheAnswerAway')]
    public function testWhoMayNoLongerWriteGetsNoAnswer(\Closure $change): void
    {
        $this->waits($this->ben, 'And how high?');
        $this->waits($this->ana, 'And how deep?');
        $change($this);
        $known = null;
        $this->during[] = function (Message $message) use (&$known): void {
            $known = $this->known($message);
        };

        $this->work();

        self::assertSame(['And how deep?'], array_column($this->asked, 'text'), 'and the others go on');
        self::assertSame([], $known, 'or the model would answer both');
        self::assertSame('unanswered', $this->statusOf('And how high?'), 'the message stays');
        self::assertNull($this->kept('And how high?'));
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function whoIsLockedOut(): iterable
    {
        yield 'somebody who writes' => [false];
        yield 'a message that waited' => [true];
    }

    /** Of two who write in the same moment one is held up until the message of the other is stored. */
    #[DataProvider('whoIsLockedOut')]
    public function testARightThatGoesWhileTheChatIsLockedIsGone(bool $waited): void
    {
        if ($waited) {
            $this->waits($this->ben, 'And how high?');
        }
        $this->whileLocked = fn () => $this->shareChat($this->chat, $this->ben, null);

        $events = $waited ? [] : $this->say($this->ben, 'And how high?');
        $this->work();

        self::assertNull($this->whileLocked);
        self::assertSame([], $this->asked);
        self::assertSame($waited ? [] : ['error'], array_column($events, 'status'));
        self::assertSame($waited ? ['unanswered'] : [], array_column($this->rows($this->chat), 'BSTATUS'));
    }

    /** A film takes minutes. Nobody waits for the one of somebody who was removed: their run ends at its next step. */
    public function testTheRunOfSomebodyRemovedHoldsNobodyUp(): void
    {
        $run = $this->runOf($this->ben);
        $run->waitForMedia();
        static::getContainer()->get(ChatRunRecords::class)->sync($run);
        self::assertSame(['message_waiting'], array_column($this->say($this->ana, 'And how deep?'), 'status'));

        $this->shareChat($this->chat, $this->ben, null);
        $this->work();

        self::assertSame(['And how deep?'], array_column($this->asked, 'text'));
    }

    public function testWhoseAllowanceIsUsedUpIsTold(): void
    {
        $this->ben->setUserLevel('NEW');
        $this->waits($this->ben, 'And how high?');
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, PlanLimitEnforcement::CONFIG_GROUP, PlanLimitEnforcement::KEY_WITHOUT_BILLING, 'true');
        $config->setValue(0, 'RATELIMITS_NEW', 'MESSAGES_TOTAL', '0');
        $this->entityManager()->flush();

        $this->work();

        self::assertSame([], $this->asked, 'they may not spend more than anywhere else');
        $ben = (int) $this->ben->getId();
        self::assertSame([
            ['IN', $ben, 'failed', 'And how high?'],
            ['OUT', $ben, 'complete', 'Ein Nutzungslimit ist erreicht, deshalb wurde keine Antwort erzeugt.'],
        ], $this->chatRows());
        self::assertNull($this->kept('And how high?'));
    }

    // --- stop, erase, copy ---

    /**
     * The two requests of a client whose person presses Stop.
     *
     * @return iterable<string, array{0: \Closure(CancelledTurns, User, array<string, mixed>): mixed}>
     */
    public static function whatStopSends(): iterable
    {
        yield 'stop-stream' => [static fn (CancelledTurns $turns, User $who, array $data) => $turns->stop($who, $data)];
        yield 'save-cancelled' => [static fn (CancelledTurns $turns, User $who, array $data) => $turns->saveReply($who, $data)];
    }

    /**
     * @param \Closure(CancelledTurns, User, array<string, mixed>): mixed $stop
     */
    #[DataProvider('whatStopSends')]
    public function testItsPersonTakesAWaitingMessageBack(\Closure $stop): void
    {
        $turns = static::getContainer()->get(CancelledTurns::class);
        $waiting = $this->waits($this->ben, 'And how high?');
        $data = ['trackId' => (string) $waiting->getTrackingId(), 'chatId' => (int) $this->chat->getId()];
        try {
            $stop($turns, $this->ana, $data);
            self::fail('Nobody else takes it back, the owner of the chat neither.');
        } catch (StreamRequestRejected) {
            self::assertSame('waiting', $this->statusOf('And how high?'));
        }

        $stop($turns, $this->ben, $data);

        self::assertSame('cancelled', $this->statusOf('And how high?'));
        self::assertNull($this->kept('And how high?'));
        $this->work();
        self::assertSame([], $this->asked);
    }

    /** The app numbers messages by the clock, and the history shows the owner the number of every message in their chats. */
    public function testTheSameNumberStopsOnlyOnesOwnAnswer(): void
    {
        $waiting = $this->waits($this->ben, 'And how high?');
        $this->said($this->newChat($this->ana), 'A message of my own.', track: $waiting->getTrackingId());

        static::getContainer()->get(CancelledTurns::class)->stop($this->ana, ['trackId' => (string) $waiting->getTrackingId()]);
        self::assertSame('waiting', $this->statusOf('And how high?'));
        $this->work();

        self::assertSame('complete', $this->statusOf('And how high?'));
        self::assertSame('OUT', $this->rows($this->chat)[1]['BDIRECT'] ?? null, 'and it is answered');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function whenAnAccountGoes(): iterable
    {
        yield 'while its message waits' => ['waits'];
        yield 'while its answer is written' => ['written'];
        yield 'while its message comes in' => ['comes in'];
    }

    /** Nothing it asked is answered, neither by itself nor along with the next message, and the next one has its turn. */
    #[DataProvider('whenAnAccountGoes')]
    public function testADeletedAccountLeavesNothingToAnswer(string $when): void
    {
        [$ana, $ben] = [(int) $this->ana->getId(), (int) $this->ben->getId()];
        $his = $this->waits($this->ben, 'My number is 555.')->getId();
        $this->waits($this->ana, 'And how deep?');
        $known = null;
        $look = function (Message $message) use (&$known): void {
            $known = $this->known($message);
        };
        $delete = fn () => static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);
        if ('written' === $when) {
            $this->during = [$delete, $look];
        } else {
            $this->during = [$look];
            $delete();
            self::assertSame('unanswered', $this->chatRows()[0][2]);
            self::assertSame(1, (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM BMESSAGEMETA WHERE BMETAKEY = ?', [WaitingTurn::META]), 'what is kept for him names where he was');
        }
        if ('comes in' === $when) {
            $this->entityManager()->getConnection()->executeStatement("UPDATE BMESSAGES SET BTEXT = 'My number is 555.', BSTATUS = 'waiting' WHERE BID = ?", [$his]);
        }

        $this->work();

        self::assertSame('written' === $when ? [$ben, $ana] : [$ana], array_column($this->asked, 'person'));
        self::assertSame([], $known);
        self::assertSame([
            ['IN', $ben, 'unanswered', 'Message deleted'],
            ['IN', $ana, 'complete', 'And how deep?'],
            ['OUT', $ana, 'complete', 'Two metres.'],
        ], $this->chatRows());
    }

    /** What others quoted goes with the account that wrote it, also where the quote still waits to be read. */
    public function testAWaitingMessageNoLongerQuotesADeletedAccount(): void
    {
        $his = $this->said($this->chat, 'My number is 555.', $this->ben);
        $this->waits($this->ana, 'Is that right?', new StreamQuote('My number is 555.', (int) $his->getId()));

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);
        // The worker is a process of its own and holds nothing it read before.
        $this->entityManager()->clear();
        $this->work();

        self::assertSame(['Is that right?'], array_column($this->asked, 'text'));
        self::assertArrayNotHasKey('quoted_text', $this->asked[0]['options']);
    }

    public function testTheRunOfADeletedAccountHoldsNobodyUp(): void
    {
        $this->runOf($this->ben);
        self::assertSame(['message_waiting'], array_column($this->say($this->ana, 'And how deep?'), 'status'));

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ben);
        $this->work();

        self::assertSame(['And how deep?'], array_column($this->asked, 'text'));
    }

    /** The chat goes with its owner, and so does everything that waited in it. */
    public function testNobodyIsAnsweredInAChatThatIsGone(): void
    {
        $this->waits($this->ben, 'And how high?');

        static::getContainer()->get(UserDeletionService::class)->deleteUser($this->ana);
        $this->work();

        self::assertSame([], $this->asked);
    }

    public function testACopyOfTheChatWaitsForNothing(): void
    {
        $this->said($this->chat, 'How wide is it?')->setStatus('processing');
        $this->entityManager()->flush();
        $this->waits($this->ben, 'And how high?');

        $copy = static::getContainer()->get(ConversationCopyService::class)->copyForUser($this->chat, $this->ana);

        self::assertSame(['complete', 'complete'], array_column($this->rows($copy), 'BSTATUS'));
    }

    // --- nothing is forgotten ---

    public function testAWaitingMessageIsNotTakenForAStuckOne(): void
    {
        $waiting = $this->waits($this->ben, 'And how high?');
        $this->entityManager()->getConnection()->executeStatement('UPDATE BMESSAGES SET BUNIXTIMES = BUNIXTIMES - 7200 WHERE BID = ?', [$waiting->getId()]);

        static::getContainer()->get(StuckChatReaper::class)->reap();

        self::assertSame('waiting', $this->statusOf('And how high?'));
    }

    /** The job of a waiting message can be lost with its worker. The scheduler starts a new one, and none beside one that is at work. */
    public function testTheSchedulerWakesAForgottenMessage(): void
    {
        $waiting = $this->waits($this->ben, 'And how high?');
        $this->worked = \count($this->queued());
        $tick = static fn (): int => new CommandTester(static::getContainer()->get(ReapStuckChatCommand::class))->execute([]);

        self::assertSame(0, $tick());
        self::assertCount($this->worked, $this->queued(), 'its own job may still come');

        $this->entityManager()->getConnection()->executeStatement('UPDATE BMESSAGES SET BUNIXTIMES = BUNIXTIMES - 600 WHERE BID = ?', [$waiting->getId()]);
        $busy = $this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ana->getId()), (int) $this->chat->getId(), '1');
        self::assertNotNull($busy);
        self::assertSame(0, $tick());
        self::assertCount($this->worked, $this->queued(), 'it waits for a reason');

        $busy->finish(ChatRun::STATUS_COMPLETE);
        self::assertSame(0, $tick());
        self::assertCount($this->worked + 1, $this->queued());
        $this->work();
        self::assertSame(['And how high?'], array_column($this->asked, 'text'));
    }

    // --- whose question an answer belongs to ---

    /**
     * @return iterable<string, array{0: bool, 1: int}>
     */
    public static function whatStandsBetween(): iterable
    {
        yield 'another message of the same person' => [true, 72];
        yield 'a message of somebody else' => [false, 72];
        yield 'a message somebody else sent in the same millisecond, so with the same number' => [false, 71];
    }

    /** A message that came in meanwhile stands between a question and its answer. */
    #[DataProvider('whatStandsBetween')]
    public function testAnAnswerIsStillPairedWithItsOwnQuestion(bool $samePerson, int $track): void
    {
        $question = $this->said($this->chat, 'How wide is the niche?', $this->ana, secondsAgo: 60, track: 71);
        $this->said($this->chat, 'What does paint cost?', $samePerson ? $this->ana : $this->ben, secondsAgo: 50, track: $track);
        $answer = $this->said($this->chat, 'Two metres.', $this->ana, 'OUT', 40, 71);
        $this->entityManager()->persist((new SearchResult())->setMessage($question)->setQuery('niche')->setTitle('Niches')->setUrl('https://example.test'));
        $this->entityManager()->flush();

        self::assertSame($question->getId(), static::getContainer()->get(SearchResultRepository::class)->findQuestionFor($answer)?->getId());
        $exchange = static::getContainer()->get(ProjectBoardExchange::class)->last((int) $this->chat->getId(), (int) $this->ana->getId());
        self::assertSame(['How wide is the niche?', 'Two metres.'], [$exchange['question']->getText(), $exchange['answer']->getText()]);
        self::assertStringContainsString('How wide is the niche?', static::getContainer()->get(ReportSnapshot::class)->ofAnswer($answer));
        if ($samePerson) {
            return;
        }
        $history = static::getContainer()->get(TurnHistoryLoader::class)->load($this->said($this->chat, 'Thanks.', $this->ana, track: 73), []);
        self::assertSame(
            ['Ana Keller: How wide is the niche?', 'Two metres.', 'Ben Maler: What does paint cost?'],
            array_values(array_map(static fn (Message $message): string => $message->getText(), $history)),
        );
    }

    // --- who learns of it ---

    public function testTheOthersLearnOfAMessageAtOnce(): void
    {
        [$chat, $ana, $ben] = [(int) $this->chat->getId(), (int) $this->ana->getId(), (int) $this->ben->getId()];
        $told = fn (): array => array_map(
            static fn (object $job): array => $job instanceof PublishChatActivity ? [$job->getChatId(), $job->getDirection(), $job->getAuthorId()] : [],
            $this->jobs(PublishChatActivity::class),
        );

        $this->say($this->ana, 'How wide is the niche?');
        $before = [[$chat, 'IN', $ana], [$chat, 'OUT', null]];
        self::assertSame($before, $told());

        $this->waits($this->ben, 'And how high?');
        self::assertSame([...$before, [$chat, 'IN', $ben]], $told());

        $this->work();
        self::assertSame([...$before, [$chat, 'IN', $ben], [$chat, 'IN', $ben], [$chat, 'OUT', null]], $told(), 'also when it no longer waits');
    }

    /** One worker may have to do everything. Then the others hear of an answer before it writes the next one. */
    public function testTheNewsOfAnAnswerDoesNotWaitForTheNextOne(): void
    {
        $chat = (int) $this->chat->getId();
        $answerNext = new AnswerWaitingMessagesCommand($chat);
        $wrote = static fn (User $person): PublishChatActivity => new PublishChatActivity($chat, 'IN', $person->getId());

        $this->waits($this->ben, 'How wide is the niche?');
        $this->waits($this->ana, 'And how high?');
        $this->workOnce();

        $queue = static::getContainer()->get('messenger.transport.async_ai_high');
        \assert($queue instanceof InMemoryTransport);
        $jobs = array_map(static fn (Envelope $job): object => $job->getMessage(), $queue->getSent());
        self::assertEquals(
            [$answerNext, $wrote($this->ben), $wrote($this->ana), $wrote($this->ben), new PublishChatActivity($chat), $answerNext],
            array_values(array_filter($jobs, static fn (object $job): bool => $job instanceof PublishChatActivity || $job instanceof AnswerWaitingMessagesCommand)),
        );
    }

    protected function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param list<int> $fileIds
     *
     * @return list<array<string, mixed>> the events of the stream
     */
    private function say(User $person, string $text, ?Chat $chat = null, array $fileIds = [], ?StreamTurnOptions $options = null, ?string $continue = null, ?StreamQuote $quote = null, ?int $editOf = null): array
    {
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($person, 'de', clientCountry: 'DE', clientTimezone: 'Europe/Berlin'),
            chatId: (string) ($chat ?? $this->chat)->getId(),
            trackId: (string) ++$this->track,
            input: new StreamUserInput($text, $fileIds, $continue, $quote, editOf: $editOf, asksAi: true),
            options: $options ?? new StreamTurnOptions(),
        );
        ob_start();
        try {
            static::getContainer()->get(ChatStreamOrchestrator::class)->run($turn, new SseWriter(captureMode: true));
        } finally {
            $frames = (string) ob_get_clean();
        }

        return self::events($frames);
    }

    /** A message that is stored while the answer to somebody else is being written; that answer is done now. */
    private function waits(User $person, string $text, ?StreamQuote $quote = null): Message
    {
        $busy = $this->running->begin(ChatRunService::ownerKeyForUser((int) $this->ana->getId()), (int) $this->chat->getId(), '1');
        self::assertNotNull($busy);
        self::assertSame(['message_waiting'], array_column($this->say($person, $text, quote: $quote), 'status'));
        $busy->finish(ChatRun::STATUS_COMPLETE);
        $message = $this->entityManager()->find(Message::class, $this->idOf($text));
        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    /** @return array<int, string> the texts everybody sees in the chat, by message */
    private function shown(): array
    {
        $this->entityManager()->clear();
        $shown = [];
        foreach (MessageApiFormatter::visible($this->entityManager()->getRepository(Message::class)->findBy(['chatId' => $this->chat->getId()], ['id' => 'ASC'])) as $message) {
            $shown[(int) $message->getId()] = $message->getText();
        }

        return $shown;
    }

    /** @return list<string> what the model reads of the chat before this message */
    private function known(Message $message): array
    {
        return array_values(array_map(
            static fn (Message $earlier): string => $earlier->getText(),
            static::getContainer()->get(TurnHistoryLoader::class)->load($message, []),
        ));
    }

    private function locks(): PersistingStoreInterface
    {
        $locks = $this->createStub(PersistingStoreInterface::class);
        $locks->method('save')->willReturnCallback(function (): void {
            [$change, $this->whileLocked] = [$this->whileLocked, null];
            $change?->__invoke();
        });

        return $locks;
    }

    /** A worker takes the jobs in their order until none is left. */
    private function work(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            if (!isset($this->queued()[$this->worked])) {
                return;
            }
            $this->workOnce();
        }
        self::fail('The queue never comes to an end.');
    }

    private function workOnce(): void
    {
        $job = $this->queued()[$this->worked++]->getMessage();
        \assert($job instanceof AnswerWaitingMessagesCommand);
        (static::getContainer()->get(AnswerWaitingMessagesCommandHandler::class))($job);
    }

    /** @return list<Envelope> the jobs that answer waiting messages, the first one first */
    private function queued(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async_ai_high');
        \assert($transport instanceof InMemoryTransport);

        return array_values(array_filter($transport->getSent(), static fn (Envelope $job): bool => $job->getMessage() instanceof AnswerWaitingMessagesCommand));
    }

    private function delayOf(int $job): int
    {
        return $this->queued()[$job]->last(DelayStamp::class)?->getDelay() ?? 0;
    }

    /** @return list<array{0: string, 1: int|null, 2: string, 3: string}> direction, person, status, text; all in the account of the owner */
    private function chatRows(): array
    {
        return array_map(function (array $row): array {
            self::assertSame($this->ana->getId(), $row['BUSERID']);

            return [$row['BDIRECT'], $row['BAUTHORID'], $row['BSTATUS'], $row['BTEXT']];
        }, $this->rows($this->chat));
    }

    private function idOf(string $text): int
    {
        return (int) $this->entityManager()->getConnection()->fetchOne('SELECT BID FROM BMESSAGES WHERE BCHATID = ? AND BTEXT = ? ORDER BY BID DESC LIMIT 1', [$this->chat->getId(), $text]);
    }

    private function statusOf(string $text): string
    {
        return (string) $this->entityManager()->getConnection()->fetchOne('SELECT BSTATUS FROM BMESSAGES WHERE BID = ?', [$this->idOf($text)]);
    }

    /** What is kept with the message until its turn comes. */
    private function kept(string $text): ?string
    {
        $kept = $this->entityManager()->getConnection()->fetchOne('SELECT BMETAVALUE FROM BMESSAGEMETA WHERE BMESSAGEID = ? AND BMETAKEY = ?', [$this->idOf($text), WaitingTurn::META]);

        return false === $kept ? null : (string) $kept;
    }

    /** A run in the background that works for this person. */
    private function runOf(User $person, ?Chat $chat = null): ChatRunState
    {
        $chat ??= $this->chat;
        $question = $this->said($chat, 'Compare the three offers.', $person);
        $id = '01JD6Q3Z8Y9X7W6V5T4S3'.str_pad((string) random_int(10, 99999), 5, '0', \STR_PAD_LEFT);
        $run = new ChatRunState($id, (int) $person->getId(), (int) $chat->getId(), (int) $question->getId(), 'test', 'test-model', 'en', '', [], 1);
        $run->shared = static::getContainer()->get(SharedChats::class)->counts($chat);
        static::getContainer()->get(ChatRunStore::class)->runs()->open($run);
        static::getContainer()->get(ChatRunRecords::class)->open($run, (int) $person->getId(), 'job', null);

        return $run;
    }

    private function fileOf(User $owner, string $name): int
    {
        $file = (new File())
            ->setUserId((int) $owner->getId())
            ->setFilePath('')
            ->setFileType('txt')
            ->setFileName($name)
            ->setFileSize(9)
            ->setFileMime('text/plain')
            ->setFileText('Some text')
            ->setStatus('extracted');
        $this->entityManager()->persist($file);
        $this->entityManager()->flush();

        return (int) $file->getId();
    }
}
