<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\MessagesGateway;

use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\MessagesGateway\ApiSessionChats;
use App\Service\MessagesGateway\ApiSessionStates;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** What happens to a session while its model still writes the summary, and after a worker died. */
final class ApiSessionSummaryRaceTest extends TestCase
{
    private const USER_ID = 123;
    private const SESSION_KEY = 'session-abc';

    private ArrayAdapter $cache;
    private ApiSessionStates $states;
    private ApiSessionSummaryService $service;
    private bool $accountExists = true;
    /** @var array<int, Chat> */
    private array $chats = [];
    /** @var list<Message> */
    private array $messages = [];
    /** @var list<\Closure(): void> what happens during the first, second … answer of the model */
    private array $meanwhile = [];
    /** @var list<string> what the model was asked */
    private array $asked = [];
    /** What goes wrong when something is stored; null for nothing. */
    private ?\Closure $onFlush = null;

    protected function setUp(): void
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, self::USER_ID);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);
        $users->method('exists')->willReturnCallback(fn (): bool => $this->accountExists);
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('findOneBy')->willReturnCallback(fn (array $by): ?Message => array_find(
            $this->messages,
            static fn (Message $message): bool => isset($by['trackingId'])
                ? $by['trackingId'] === $message->getTrackingId()
                : 'api_session' === $message->getTopic() && $message->getChatId() === $by['chatId'],
        ));
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());
        $em->method('persist')->willReturnCallback($this->keep(...));
        $em->method('flush')->willReturnCallback(function (): void {
            null === $this->onFlush || ($this->onFlush)();
        });
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturnCallback(fn (int $id): ?Chat => $this->chats[$id] ?? null);
        $chats->method('isDeleted')->willReturnCallback(fn (int $id): bool => !isset($this->chats[$id]));
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getSummaryModelConfig')->willReturn(['provider' => 'groq', 'model' => 'test-summary-model', 'model_id' => 42]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('chat')->willReturnCallback(function (array $messages): array {
            $this->asked[] = (string) $messages[1]['content'];
            $number = \count($this->asked);
            (array_shift($this->meanwhile) ?? static fn (): null => null)();

            return ['content' => 'Summary '.$number.'.', 'usage' => []];
        });
        $this->cache = new ArrayAdapter();
        $this->states = new ApiSessionStates($this->cache, new LockFactory(new InMemoryStore()));
        $this->service = new ApiSessionSummaryService(
            $ai,
            $models,
            $this->createStub(RateLimitService::class),
            $this->states,
            new ApiSessionChats($em, $chats, $messages, new MockClock()),
            $users,
            new NullLogger(),
        );
    }

    /** Such requests do not wait for the model. They are in the chat at once, and in the next summary. */
    public function testRequestsThatComeMeanwhileAreInTheChatAtOnce(): void
    {
        $all = array_map(static fn (int $number): string => 'Task '.$number.' '.str_repeat('x', 1400), range(1, 30));
        $this->meanwhile = [function () use ($all): void {
            foreach (\array_slice($all, 1) as $request) {
                $this->record($request);
            }
            self::assertSame($all, $this->requests(), 'the model still writes');
        }];

        $this->record($all[0]);

        self::assertSame($all, $this->requests());
        self::assertSame(['Summary 1.', 29, null], [$this->state()['summary'], $this->state()['countSinceRefresh'], $this->state()['turn']]);
        self::assertCount(1, $this->asked);

        $this->record('One more');

        self::assertSame('Summary 2.', $this->state()['summary']);
        self::assertStringContainsString('One more', $this->asked[1]);
        self::assertSame([...$all, 'One more'], $this->requests());
        self::assertSame('[Session log] Summary 2.', $this->inOrder()[62]->getText(), 'the summary is the last of all messages');
        self::assertCount(1, $this->chats);
    }

    public function testASummaryThatComesTooLateChangesNothing(): void
    {
        $this->meanwhile = [function (): void {
            $this->change(['turn' => ['until' => time()] + $this->state()['turn']]);
            $this->record('Second task');
        }];

        $this->record('First task');

        self::assertCount(2, $this->asked);
        self::assertStringContainsString('First task', $this->asked[1]);
        self::assertSame(['First task', 'Second task'], $this->requests());
        self::assertSame(['Summary 2.', []], [$this->state()['summary'], $this->state()['pending']]);
        self::assertSame('[Session log] Summary 2.', $this->inOrder()[4]->getText());
    }

    /** The queue hands a request out again when its worker died, or when it took very long. */
    public function testARequestThatComesAgainIsWrittenOnce(): void
    {
        $this->meanwhile = [fn () => $this->record('First task', 1)];

        $this->record('First task', 1);
        $this->record('First task', 1);

        self::assertCount(2, $this->asked, 'the second worker did not wait for the one that may be dead');
        self::assertSame(['First task'], $this->requests());
        self::assertSame('Summary 2.', $this->state()['summary']);

        $this->record('First task', 2);
        self::assertSame(['First task', 'First task'], $this->requests(), 'a person may ask the same twice');
    }

    public function testAWorkerThatDiedBeforeItCouldRememberTheChatLeavesNoSecondOne(): void
    {
        $this->record('First task', 1);
        $this->cache->clear();

        $this->record('First task', 1);
        self::assertEqualsWithDelta(time(), $this->state()['chatMadeAt'], 5, 'another database node may not have the chat yet');
        $this->record('Second task', 2);

        self::assertSame(['First task', 'Second task'], $this->requests());
        self::assertSame([$this->state()['chatId']], array_keys($this->chats));
    }

    public function testASessionThatGoesOnWithoutItsChatKeepsNothingOfIt(): void
    {
        $this->record('The secret plan');
        $chatId = (int) $this->state()['chatId'];
        $this->change(['lastRefreshAt' => time() - 3600]);
        $this->meanwhile = [function () use ($chatId): void {
            $this->deleteChat($chatId);
            $this->states->forgetChats([$chatId]);
            $this->record('Something new');
        }];

        $this->record('More of the secret plan');

        self::assertSame(['Something new'], $this->requests());
        self::assertStringNotContainsString('secret', $this->asked[2]);
        self::assertSame(['Summary 3.', []], [$this->state()['summary'], $this->state()['pending']]);
        self::assertSame([$this->state()['chatId']], array_keys($this->chats));
    }

    /** Whoever deleted it forgot the state just before the worker wrote it again. */
    public function testAChatDeletedInBetweenLeavesNoState(): void
    {
        $this->record('The secret plan');
        $chatId = (int) $this->state()['chatId'];
        $this->change(['lastRefreshAt' => time() - 3600]);
        // The state stays, as when the worker writes it just after it was forgotten.
        $this->meanwhile = [fn () => $this->deleteChat($chatId)];

        $this->record('More of the secret plan');

        self::assertCount(2, $this->asked);
        self::assertSame(ApiSessionStates::EMPTY, $this->state());
        self::assertSame([], $this->messages);
    }

    /** The account was still there when the worker read it, and is deleted while it waits for the lock. */
    public function testNothingIsKeptForADeletedAccount(): void
    {
        $this->accountExists = false;

        $this->record('First task');

        self::assertSame([[], [], []], [$this->chats, $this->messages, $this->asked]);
        self::assertSame([], array_filter($this->cache->getValues()));
    }

    /** The queue was behind when the person deleted the chat. */
    public function testARequestFromBeforeTheDeletionDoesNotBringTheChatBack(): void
    {
        $this->record('The secret plan');
        $chatId = (int) $this->state()['chatId'];
        $this->deleteChat($chatId);
        $this->states->forgetChats([$chatId]);

        $this->record('More of the secret plan', at: time() - 5);
        self::assertSame([[], []], [$this->chats, $this->messages]);

        $this->record('Something new');
        $this->record('Late, and still secret', at: time() - 5);
        self::assertSame(['Something new'], $this->requests());
    }

    /** The chat is gone, and whoever deleted it has not said so yet. */
    public function testAWorkerThatIsFasterThanTheDeletionDoesNotBringTheChatBack(): void
    {
        $this->record('The secret plan');
        $chatId = (int) $this->state()['chatId'];
        $this->change(['chatMadeAt' => time() - 60]);
        $this->deleteChat($chatId);

        $this->record('More of the secret plan');
        $this->states->forgetChats([$chatId]);
        self::assertSame([[], []], [$this->chats, $this->messages]);

        $this->record('Something new');
        self::assertSame(['Something new'], $this->requests());
    }

    /** Its request comes again, and by then the person has deleted the chat. */
    public function testAWorkerThatDiedBeforeTheStateDoesNotBringTheDeletedChatBack(): void
    {
        $at = microtime(true);
        $this->record('The secret plan', 1, $at);
        $chatId = (int) $this->state()['chatId'];
        $this->cache->deleteItem(self::stateKey());
        $this->deleteChat($chatId);
        $this->states->forgetChats([$chatId]);

        $this->record('The secret plan', 1, $at);

        self::assertSame([[], []], [$this->chats, $this->messages]);
    }

    /** Redis does not take the time of the deletion. Whoever deletes the chats finds out, and their text is gone all the same. */
    public function testADeletionRedisDidNotTakeLeavesNoTextAndIsReported(): void
    {
        $cache = new class extends ArrayAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return !str_ends_with($item->getKey(), '.deleted') && parent::save($item);
            }
        };
        $states = new ApiSessionStates($cache, new LockFactory(new InMemoryStore()));
        $states->write('api_session_summary.a', ['summary' => 'The secret plan.', 'chatId' => 7] + ApiSessionStates::EMPTY);
        $states->write('api_session_summary.b', ['summary' => 'Another one.', 'chatId' => 8] + ApiSessionStates::EMPTY);

        $reported = null;
        try {
            $states->forgetChats([7, 8]);
        } catch (\RuntimeException $e) {
            $reported = $e->getMessage();
        }

        self::assertSame('Redis did not take the deletion of a session chat.', $reported);
        self::assertSame([], array_filter($cache->getValues()));
    }

    /** A request that failed waits until somebody hands it out again, and the state is long gone then. */
    public function testTheTimeOfADeletionOutlivesTheState(): void
    {
        $clock = new MockClock();
        $states = new ApiSessionStates(new ArrayAdapter(clock: $clock), new LockFactory(new InMemoryStore()));
        $states->write('api_session_summary.s', ['chatId' => 7] + ApiSessionStates::EMPTY);

        $clock->modify('+20 days');
        self::assertSame(ApiSessionStates::EMPTY, $states->read('api_session_summary.s'));
        $states->forgetChats([7]);
        $clock->modify('+20 days');

        self::assertEqualsWithDelta(microtime(true), $states->deletedAt('api_session_summary.s'), 5);
    }

    /** The first one was held up, or handed out again. The chat shows when each was answered. */
    public function testRequestsStandInTheOrderTheyWereAnswered(): void
    {
        $this->record('Second task', at: 1_798_800_060);
        $this->record('First task', at: 1_798_800_000);

        self::assertSame(['First task', 'Second task'], $this->requests());
        self::assertSame([1_798_800_000, 1_798_800_060], [$this->inOrder()[0]->getUnixTimestamp(), $this->inOrder()[2]->getUnixTimestamp()]);
        self::assertSame('api_session', $this->inOrder()[4]->getTopic());
    }

    public function testARequestTheDatabaseDidNotTakeIsForTheQueueToHandOutAgain(): void
    {
        $this->onFlush = static fn () => throw new \RuntimeException('database down');
        $thrown = null;
        try {
            $this->record('First task', 1);
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        self::assertSame('database down', $thrown, 'The queue has to know.');
        self::assertSame([], array_filter($this->cache->getValues()));

        $this->onFlush = null;
        $this->chats = [];
        $this->record('First task', 1);

        self::assertSame(['First task'], $this->requests());
    }

    /** The request is in the chat, so the queue need not hand it out again. The turn is given back before that. */
    public function testASummaryTheDatabaseDidNotTakeIsLeftToTheNextRequest(): void
    {
        $this->meanwhile = [function (): void {
            $this->onFlush = static fn () => throw new \RuntimeException('database down');
        }];

        $this->record('First task');

        self::assertNull($this->state()['turn']);
        self::assertSame(['First task'], $this->requests());

        $this->onFlush = null;
        $this->change(['lastRefreshAt' => time() - 3600]);
        $this->record('Second task');

        self::assertSame('Summary 2.', $this->state()['summary']);
        self::assertSame('[Session log] Summary 2.', $this->inOrder()[4]->getText());
    }

    /** Otherwise a worker that dies in between leaves a state that a deletion does not find. */
    public function testWhatLeadsToTheStateIsWrittenFirst(): void
    {
        $cache = new TraceableAdapter(new ArrayAdapter());
        (new ApiSessionStates($cache, new LockFactory(new InMemoryStore())))->write('s', ['chatId' => 7] + ApiSessionStates::EMPTY);

        $saved = array_values(array_filter($cache->getCalls(), static fn (object $call): bool => 'save' === $call->name));
        self::assertSame([['api_session_summary.chat.7' => true], ['s' => true]], array_column($saved, 'result'));
    }

    private function record(string $request, ?int $id = null, ?float $at = null): void
    {
        $this->service->record(self::USER_ID, self::SESSION_KEY, 'kilo-code', 'z-ai/glm-5.3', $request, 'Done.', requestId: $id, at: $at);
    }

    private function keep(object $entity): void
    {
        static $id = 0;
        new \ReflectionProperty($entity, 'id')->setValue($entity, ++$id);
        if ($entity instanceof Chat) {
            $this->chats[$id] = $entity;
        } elseif ($entity instanceof Message) {
            $this->messages[] = $entity;
        }
    }

    private function deleteChat(int $chatId): void
    {
        unset($this->chats[$chatId]);
        $this->messages = array_values(array_filter($this->messages, static fn (Message $message): bool => $chatId !== $message->getChatId()));
    }

    /** @return list<Message> as a chat shows them: by time, and within a second by id */
    private function inOrder(): array
    {
        $messages = $this->messages;
        usort($messages, static fn (Message $a, Message $b): int => [$a->getUnixTimestamp(), $a->getId()] <=> [$b->getUnixTimestamp(), $b->getId()]);

        return $messages;
    }

    /** @return list<string> the requests in the chat */
    private function requests(): array
    {
        $requests = array_filter($this->inOrder(), static fn (Message $message): bool => 'IN' === $message->getDirection());

        return array_values(array_map(static fn (Message $message): string => (string) $message->getText(), $requests));
    }

    /** @param array<string, mixed> $values */
    private function change(array $values): void
    {
        $this->states->write(self::stateKey(), $values + $this->state());
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return $this->states->read(self::stateKey());
    }

    private static function stateKey(): string
    {
        return ApiSessionStates::key(self::USER_ID, self::SESSION_KEY);
    }
}
