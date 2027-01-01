<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\MessagesGateway;

use App\AI\Messages\ApiSessionClient;
use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Message\SummarizeApiSessionCommand;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\MessagesGateway\ApiSessionChatNotHereYetException;
use App\Service\MessagesGateway\ApiSessionChats;
use App\Service\MessagesGateway\ApiSessionStates;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Unit tests for the chat of an API session and its debounced summary.
 *
 * The contract under test:
 * - every request and its answer go into the chat at once,
 * - the FIRST request of a session is summed up immediately,
 * - subsequent requests inside the debounce window only wait for the next
 *   summary (no AI call),
 * - the Nth waiting request forces a refresh,
 * - a summarizer failure keeps the pending excerpts so the next command
 *   retries the fold.
 */
final class ApiSessionSummaryServiceTest extends TestCase
{
    private const USER_ID = 123;
    private const SESSION_KEY = 'session-abc';

    private ApiSessionSummaryService $service;
    private ArrayAdapter $cache;
    private AiFacade&MockObject $aiFacade;
    private RateLimitService&MockObject $rateLimitService;
    private EntityManagerInterface&MockObject $em;
    private User $user;
    private Chat $existingChat;
    private ChatRepository&Stub $chats;
    private UserRepository&Stub $users;
    private MessageRepository&Stub $messages;
    /** The line that sums the session up; null before the first summary. */
    private ?Message $sessionLog = null;
    private MockClock $clock;
    /** Whether the session's chat is still there; a test deletes it in between. */
    private bool $chatExists = true;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->rateLimitService = $this->createMock(RateLimitService::class);
        $this->em = $this->createMock(EntityManagerInterface::class);

        $modelConfigService = $this->createMock(ModelConfigService::class);
        $modelConfigService->method('getSummaryModelConfig')->willReturn([
            'provider' => 'groq',
            'model' => 'test-summary-model',
            'model_id' => 42,
        ]);
        $modelConfigService->method('getModelName')->willReturnMap([[77, 'z-ai/glm-5.3'], [78, 'llama-4']]);
        $modelConfigService->method('getProviderForModel')->willReturnMap([[77, 'tensorx'], [78, 'groq']]);

        $this->user = new User();
        self::assignId($this->user, self::USER_ID);
        $this->users = $this->createStub(UserRepository::class);
        $this->users->method('find')->willReturn($this->user);
        $this->users->method('exists')->willReturn(true);

        $this->existingChat = new Chat();
        $this->existingChat->setUserId(self::USER_ID);
        self::assignId($this->existingChat, 7);
        $this->chats = $this->createStub(ChatRepository::class);
        $this->chats->method('find')->willReturnCallback(fn (): ?Chat => $this->chatExists ? $this->existingChat : null);
        $this->chats->method('isDeleted')->willReturnCallback(fn (int $id): bool => 7 === $id && !$this->chatExists);

        $this->clock = new MockClock();
        $this->messages = $this->createStub(MessageRepository::class);
        $this->messages->method('findOneBy')->willReturnCallback(fn (array $by): ?Message => isset($by['trackingId']) ? null : $this->sessionLog);
        $this->em->method('wrapInTransaction')->willReturnCallback(static fn (callable $work): mixed => $work());

        $this->service = new ApiSessionSummaryService(
            $this->aiFacade,
            $modelConfigService,
            $this->rateLimitService,
            new ApiSessionStates($this->cache, new LockFactory(new InMemoryStore())),
            new ApiSessionChats($this->em, $this->chats, $this->messages, $this->clock),
            $this->users,
            new NullLogger(),
        );
    }

    public function testFirstRequestRefreshesImmediatelyAndMetersTheSummarizer(): void
    {
        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->willReturn([
                'content' => 'The session refactors the billing module.',
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20],
                'provider' => 'groq',
                'model' => 'test-summary-model',
            ]);

        // The summarizer's own cost must land in BUSELOG under API_SUMMARY.
        $this->rateLimitService->expects($this->once())
            ->method('recordUsage')
            ->with(
                $this->isInstanceOf(User::class),
                'SORTING',
                $this->callback(fn (array $meta) => 'API_SUMMARY' === $meta['source']),
            );

        // Chat + IN turn + OUT turn + summary are created and flushed. Mimic
        // Doctrine's identity assignment — setMeta() needs the message to
        // have an ID post-flush.
        $this->em->expects($this->exactly(4))
            ->method('persist')
            ->willReturnCallback(fn (object $entity) => self::assignId($entity));
        $this->em->expects($this->atLeastOnce())->method('flush');

        $this->record('Fix the invoice rounding bug', 'Done, patched InvoiceCalculator.');

        $state = $this->readState();
        $this->assertSame('The session refactors the billing module.', $state['summary']);
        $this->assertSame([], $state['pending']);
        $this->assertSame(0, $state['countSinceRefresh']);
        $this->assertGreaterThan(0, $state['lastRefreshAt']);
    }

    /** In a coding client the person chose the model, and with it the provider that reads their code. */
    public function testTheModelOfACodingSessionWritesItsSummary(): void
    {
        $this->em->method('persist')->willReturnCallback(fn (object $entity) => self::assignId($entity));
        $this->aiFacade->expects($this->once())->method('chat')
            ->with($this->anything(), $this->anything(), $this->callback(static fn (array $options): bool => ['tensorx', 'z-ai/glm-5.3', 4096] === [$options['provider'], $options['model'], $options['max_tokens']]))
            ->willReturn(['content' => 'The session fixes the CSV parser.', 'usage' => [], 'provider' => 'tensorx', 'model' => 'z-ai/glm-5.3']);
        $this->rateLimitService->expects($this->once())->method('recordUsage')
            ->with($this->anything(), 'SORTING', $this->callback(static fn (array $meta): bool => 77 === $meta['model_id']));

        $this->service->record(self::USER_ID, self::SESSION_KEY, 'kilo-code', 'z-ai/glm-5.3', 'Fix the parser', 'Done.', summaryModelId: 77);

        $this->assertSame('The session fixes the CSV parser.', $this->readState()['summary']);
    }

    public function testASessionNoModelMayReadKeepsThePersonsOwnWords(): void
    {
        $this->aiFacade->expects($this->never())->method('chat');
        $this->rateLimitService->expects($this->never())->method('recordUsage');

        $this->service->record(self::USER_ID, self::SESSION_KEY, 'kilo-code', 'claude-opus-5-6', 'Fix the parser', 'Done.', summaryModelId: SummarizeApiSessionCommand::NO_MODEL);

        $this->assertSame('Fix the parser', $this->readState()['summary']);
    }

    /**
     * The person went on with another model. An answer of the one before that
     * arrives late must not hand its provider what the new one was asked.
     */
    public function testALateAnswerGetsNothingOfAnotherModel(): void
    {
        $turns = [];
        $read = [];
        $this->em->method('persist')->willReturnCallback(function (object $entity) use (&$turns): void {
            self::assignId($entity);
            $turns[] = $entity;
        });
        $this->aiFacade->method('chat')->willReturnCallback(static function (array $messages, int $userId, array $options) use (&$read): array {
            $read[] = [$options['provider'], $messages[1]['content']];

            return ['content' => 'Summary '.\count($read).' by '.$options['provider'].'.', 'usage' => []];
        });
        $ask = fn (string $request, ?int $model) => $this->service->record(self::USER_ID, self::SESSION_KEY, 'kilo-code', 'model', $request, 'Done.', summaryModelId: $model);

        $ask('Fix the parser', 77);
        $ask('Secret plan for the other provider', 77);
        $this->seedState(['lastRefreshAt' => 1] + $this->readState());
        $ask('Late question', 78);
        $this->seedState(['lastRefreshAt' => 1] + $this->readState());
        $ask('Now the docs', 77);

        self::assertSame(['tensorx', 'groq', 'tensorx'], array_column($read, 0));
        self::assertStringContainsString('Late question', $read[1][1]);
        self::assertStringNotContainsString('Secret plan', $read[1][1]);
        self::assertStringNotContainsString('Summary 1', $read[1][1]);
        self::assertStringNotContainsString('Late question', $read[2][1]);
        self::assertStringNotContainsString('Summary 2', $read[2][1]);
        $texts = array_map(static fn (Message $message): string => (string) $message->getText(), array_values(array_filter($turns, static fn (object $entity): bool => $entity instanceof Message)));
        self::assertContains('Secret plan for the other provider', $texts, 'the chat keeps every turn');
        self::assertSame('[Session log] Summary 1 by tensorx. Summary 2 by groq. Summary 3 by tensorx.', end($texts));
    }

    /** No model folds the new requests in, so the task the session began with has to stay by itself. */
    public function testALaterRefreshWithoutAModelKeepsTheStartOfTheSession(): void
    {
        $this->em->method('persist')->willReturnCallback(fn (object $entity) => self::assignId($entity));
        $this->aiFacade->expects($this->never())->method('chat');
        $start = 'Fix the CSV parser. '.str_repeat('It fails on quoted fields. ', 30);

        foreach ([$start, 'Now add a test for quotes. '.str_repeat('Cover each case. ', 60), 'And update the changelog'] as $request) {
            $this->service->record(self::USER_ID, self::SESSION_KEY, 'kilo-code', 'claude-opus-5-6', $request, 'Done.', summaryModelId: SummarizeApiSessionCommand::NO_MODEL);
            $summary = trim($this->readState()['start'].' '.$this->readState()['summary']);
            self::assertStringStartsWith('Fix the CSV parser.', $summary);
            self::assertStringContainsString(substr($request, 0, 24), $summary);
            self::assertLessThanOrEqual(601, mb_strlen($summary));
            $this->seedState(['lastRefreshAt' => 0] + $this->readState());
        }
    }

    public function testRequestInsideDebounceWindowGoesIntoTheChatAndWaitsForTheSummary(): void
    {
        $this->seedState([
            'summary' => 'Existing summary.',
            'pending' => [],
            'countSinceRefresh' => 1,
            'lastRefreshAt' => time(), // refresh just happened
            'chatId' => 7,
        ]);

        $this->aiFacade->expects($this->never())->method('chat');
        $written = [];
        $this->em->method('persist')->willReturnCallback(static function (object $entity) use (&$written): void {
            $written[] = $entity instanceof Message ? [$entity->getChatId(), $entity->getDirection(), $entity->getText()] : [];
        });
        $this->sessionLog = (new Message())->setText('[Session log] Existing summary.');

        $this->record('Second request', 'Second response');

        $this->assertSame([[7, 'IN', 'Second request'], [7, 'OUT', 'Second response']], $written);
        $this->assertSame('[Session log] Existing summary.', $this->sessionLog->getText());
        $this->assertSame($this->clock->now()->getTimestamp() + 1, $this->sessionLog->getUnixTimestamp(), 'the summary stays last');

        $state = $this->readState();
        $this->assertSame('Existing summary.', $state['summary']);
        $this->assertCount(1, $state['pending']);
        $this->assertStringContainsString('Second request', $state['pending'][0]['text']);
        $this->assertSame(2, $state['countSinceRefresh']);
    }

    public function testNthBufferedRequestForcesRefresh(): void
    {
        $this->seedState([
            'summary' => 'Existing summary.',
            'pending' => ['Request: a\nResponse: b'],
            'countSinceRefresh' => 4, // this call makes 5 → REFRESH_EVERY_N_REQUESTS
            'lastRefreshAt' => time(),
            'chatId' => 7,
        ]);

        $existingMessage = new Message();
        $existingMessage->setText('old summary text');
        self::assignId($existingMessage);
        $this->sessionLog = $existingMessage;

        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->willReturn(['content' => 'Updated rolling summary.', 'usage' => []]);

        $this->record('Fifth request', 'Fifth response');

        // The single summary message is updated in place, not duplicated, and
        // labelled so it never reads as a message someone sent.
        $this->assertSame('[Session log] Updated rolling summary.', $existingMessage->getText());

        $state = $this->readState();
        $this->assertSame('Updated rolling summary.', $state['summary']);
        $this->assertSame([], $state['pending']);
        $this->assertSame(0, $state['countSinceRefresh']);
    }

    public function testSummarizerPromptPinsEnglishFromTheRequestExcerpt(): void
    {
        $this->em->method('persist')->willReturnCallback(fn (object $entity) => self::assignId($entity));
        $this->em->method('flush');

        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->with($this->callback(function (array $messages): bool {
                $system = (string) ($messages[0]['content'] ?? '');

                return str_contains($system, 'Write the summary in English')
                    && str_contains($system, 'write your reply in English')
                    && str_contains($system, 'do not translate quoted');
            }))
            ->willReturn(['content' => 'Asked who the assistant is.', 'usage' => []]);

        $this->recordWithUserLanguage('de', 'who are you?', 'I am a helpful assistant.');
    }

    public function testSummarizerPromptPinsGermanWhenBitteIsTheRequestAnchor(): void
    {
        $this->em->method('persist')->willReturnCallback(fn (object $entity) => self::assignId($entity));
        $this->em->method('flush');

        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->with($this->callback(function (array $messages): bool {
                $system = (string) ($messages[0]['content'] ?? '');

                return str_contains($system, 'Write the summary in German')
                    && str_contains($system, 'write your reply in German');
            }))
            ->willReturn(['content' => 'Der Nutzer bat um das Öffnen einer Datei.', 'usage' => []]);

        $this->recordWithUserLanguage('en', 'Bitte öffne die Datei', 'Opened.');
    }

    public function testSummarizerPromptFallsBackToAccountLocaleOnALanguageTie(): void
    {
        $this->em->method('persist')->willReturnCallback(fn (object $entity) => self::assignId($entity));
        $this->em->method('flush');

        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->with($this->callback(function (array $messages): bool {
                $system = (string) ($messages[0]['content'] ?? '');

                return str_contains($system, 'Write the summary in Spanish')
                    && str_contains($system, 'write your reply in Spanish');
            }))
            ->willReturn(['content' => 'Resumen de la sesión.', 'usage' => []]);

        // qué (es) and is (en) score equally; do not pick English by array order.
        $this->recordWithUserLanguage('es', 'qué is', 'ok');
    }

    public function testSummarizerPromptFallsBackToAccountLocaleWhenExcerptHasNoSignal(): void
    {
        $this->em->method('persist')->willReturnCallback(fn (object $entity) => self::assignId($entity));
        $this->em->method('flush');

        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->with($this->callback(function (array $messages): bool {
                $system = (string) ($messages[0]['content'] ?? '');

                return str_contains($system, 'Write the summary in Spanish')
                    && str_contains($system, 'write your reply in Spanish');
            }))
            ->willReturn(['content' => 'Resumen de la sesión.', 'usage' => []]);

        $this->recordWithUserLanguage('es', 'ok', 'done');
    }

    /**
     * The thread must show what the external client saw: the real user turn,
     * the real assistant turn, and the rolling summary as a labelled log —
     * never the recap alone (#2023).
     */
    public function testRefreshPersistsTurnsAndLabelsTheSummary(): void
    {
        $this->aiFacade->method('chat')->willReturn(['content' => 'Greeting exchanged.', 'usage' => []]);

        $persisted = [];
        $this->em->method('persist')->willReturnCallback(
            function (object $entity) use (&$persisted): void {
                self::assignId($entity);
                $persisted[] = $entity;
            }
        );
        $this->em->method('flush');

        $this->record('hi', 'Hallo! Wie kann ich dir heute helfen?');

        $messages = array_values(array_filter($persisted, static fn (object $e): bool => $e instanceof Message));
        self::assertCount(3, $messages);

        [$userTurn, $assistantTurn, $summary] = $messages;

        self::assertSame('IN', $userTurn->getDirection());
        self::assertSame('CHAT', $userTurn->getTopic());
        self::assertSame('hi', $userTurn->getText());
        self::assertSame('complete', $userTurn->getStatus());

        self::assertSame('OUT', $assistantTurn->getDirection());
        self::assertSame('CHAT', $assistantTurn->getTopic());
        self::assertSame('Hallo! Wie kann ich dir heute helfen?', $assistantTurn->getText());
        self::assertSame('complete', $assistantTurn->getStatus());

        self::assertSame('OUT', $summary->getDirection());
        self::assertSame('api_session', $summary->getTopic());
        self::assertSame('[Session log] Greeting exchanged.', $summary->getText());

        self::assertSame($this->clock->now()->getTimestamp(), $userTurn->getUnixTimestamp());
        self::assertSame($userTurn->getUnixTimestamp(), $assistantTurn->getUnixTimestamp(), 'the order of the ids tells them apart');
        self::assertSame($userTurn->getTrackingId(), $assistantTurn->getTrackingId(), 'they belong together');
        self::assertGreaterThan(
            $assistantTurn->getUnixTimestamp(),
            $summary->getUnixTimestamp(),
            'the summary lands after the turns so list previews keep showing the trail'
        );
    }

    public function testSummarizerFailureKeepsPendingExcerptsForRetry(): void
    {
        $this->aiFacade->expects($this->once())
            ->method('chat')
            ->willThrowException(new \RuntimeException('provider down'));

        $written = [];
        $this->em->method('persist')->willReturnCallback(static function (object $entity) use (&$written): void {
            self::assignId($entity);
            $written[] = $entity instanceof Message ? $entity->getText() : 'the chat';
        });
        $this->rateLimitService->expects($this->never())->method('recordUsage');

        $this->record('Request text', 'Response text');

        $this->assertSame(['the chat', 'Request text', 'Response text'], $written, 'the chat does not wait for the model');

        $state = $this->readState();
        $this->assertSame('', $state['summary']);
        $this->assertCount(1, $state['pending']);
        $this->assertSame(0, $state['lastRefreshAt'], 'a failed fold must stay due for retry');
    }

    /** The session goes on after its chat is deleted: a new chat, and nothing of the old one in it. */
    public function testASessionWhoseChatIsDeletedStartsAnew(): void
    {
        $this->seedState($this->longState());
        $this->chatExists = false;
        $asked = '';
        $this->aiFacade->expects($this->once())->method('chat')->willReturnCallback(static function (array $messages) use (&$asked): array {
            $asked = (string) $messages[1]['content'];

            return ['content' => 'Something new.', 'usage' => []];
        });
        $stored = [];
        $this->em->method('persist')->willReturnCallback(static function (object $entity) use (&$stored): void {
            self::assignId($entity);
            $stored[] = $entity instanceof Message ? $entity->getText() : '';
        });

        $this->record('New question', 'New answer');

        self::assertStringContainsString('New question', $asked);
        self::assertStringNotContainsString('secret plan', $asked.implode(' ', $stored));
        self::assertSame(['Something new.', 999], [$this->readState()['summary'], $this->readState()['chatId']]);
    }

    /** Another worker made the chat a moment ago, on another node of the database. */
    public function testAChatThisNodeDoesNotSeeYetIsNotTakenForDeleted(): void
    {
        $before = ['countSinceRefresh' => 0, 'lastRefreshAt' => time(), 'chatMadeAt' => $this->clock->now()->getTimestamp() - 1] + $this->longState();
        $this->seedState($before);
        $this->chatExists = false;
        $this->em->expects($this->never())->method('persist');

        try {
            $this->record('Go on', 'Ok');
            self::fail('The queue has to hand the request out again.');
        } catch (ApiSessionChatNotHereYetException) {
        }
        self::assertSame($before, $this->readState());
    }

    public function testWhatTheQueueHandsOutAgainGoesIntoTheChatThatIsHereNow(): void
    {
        $this->seedState(['countSinceRefresh' => 0, 'lastRefreshAt' => time(), 'chatMadeAt' => $this->clock->now()->getTimestamp() - 1] + $this->longState());

        $this->record('Go on', 'Ok');

        self::assertSame(['The secret plan.', 7, 2], [$this->readState()['summary'], $this->readState()['chatId'], \count($this->readState()['pending'])]);
    }

    /** The model had read the chat already, so nothing it wrote is kept. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAChatDeletedWhileTheModelAnswersDoesNotComeBack(bool $modelAnswers): void
    {
        $this->seedState($this->longState());
        $this->aiFacade->expects($this->once())->method('chat')->willReturnCallback(function () use ($modelAnswers): array {
            $this->chatExists = false;

            return $modelAnswers ? ['content' => 'The secret plan goes on.', 'usage' => []] : throw new \RuntimeException('provider down');
        });
        $written = [];
        $this->em->method('persist')->willReturnCallback(static function (object $entity) use (&$written): void {
            $written[] = $entity instanceof Message ? $entity->getText() : '';
        });

        $this->record('Go on', 'Ok');

        $left = $this->readState();
        self::assertEqualsWithDelta(time(), $left['deletedAt'], 2);
        self::assertEquals(ApiSessionStates::EMPTY, ['deletedAt' => 0] + $left, 'nothing of the chat is kept');
        self::assertSame(['Go on', 'Ok'], $written, 'written before, and deleted with the chat');
    }

    /**
     * @return array<string, mixed> a session that is due for its next summary
     */
    private function longState(): array
    {
        return [
            'summary' => 'The secret plan.',
            'pending' => ["Request: more of the secret plan\nResponse: ok"],
            'countSinceRefresh' => 4,
            'lastRefreshAt' => time() - 3600,
            'chatId' => 7,
        ];
    }

    /**
     * Assign a database identity in-memory, like Doctrine does on flush.
     */
    private static function assignId(object $entity, int $id = 999): void
    {
        $ref = new \ReflectionProperty($entity::class, 'id');
        $ref->setValue($entity, $id);
    }

    public function testDesktopSessionIsTitledInTheAccountTimezone(): void
    {
        $this->user->setUserDetails(['timezone' => 'Europe/Berlin']);
        $this->aiFacade->method('chat')->willReturn(['content' => 'Slides drafted.', 'usage' => []]);

        $created = null;
        $this->em->expects($this->atLeastOnce())
            ->method('persist')
            ->willReturnCallback(function (object $entity) use (&$created): void {
                self::assignId($entity);
                if ($entity instanceof Chat && null === $created) {
                    $created = $entity;
                }
            });

        $this->record('Make 3 slides', 'Done', ApiSessionClient::DESKTOP);

        self::assertInstanceOf(Chat::class, $created);
        $stamp = ApiSessionClient::localStamp($this->user);
        self::assertSame(ApiSessionClient::label(ApiSessionClient::DESKTOP).' · '.$stamp, $created->getTitle());
    }

    public function testContinuingDesktopSessionReplacesAClaudeCodeTitle(): void
    {
        $this->existingChat->setTitle('Claude Code · 2026-09-25 15:11');
        $this->seedState([
            'summary' => 'Existing summary.',
            'pending' => ['Request: a\nResponse: b'],
            'countSinceRefresh' => 4,
            'lastRefreshAt' => time(),
            'chatId' => 7,
        ]);
        $this->aiFacade->method('chat')->willReturn(['content' => 'Updated.', 'usage' => []]);
        $this->em->method('persist')->willReturnCallback(static fn (object $entity) => self::assignId($entity));

        $this->record('Next step', 'Ok', ApiSessionClient::DESKTOP);

        self::assertSame('Synaplan Desktop · 2026-09-25 15:11', $this->existingChat->getTitle());
    }

    public function testDemoSummarizerStoresTheRequestInsteadOfTheCannedReply(): void
    {
        $this->useSummaryProvider('test', 'test-model');
        $this->aiFacade->expects($this->never())->method('chat');

        $messages = [];
        $this->em->expects($this->atLeastOnce())
            ->method('persist')
            ->willReturnCallback(function (object $entity) use (&$messages): void {
                self::assignId($entity);
                if ($entity instanceof Message) {
                    $messages[] = $entity;
                }
            });

        $this->record('Make three slides about Q3', 'Done.');

        $state = $this->readState();
        self::assertSame('Make three slides about Q3', $state['summary']);
        $summary = null;
        foreach ($messages as $message) {
            $text = (string) $message->getText();
            self::assertStringNotContainsString('picsum', $text);
            self::assertStringNotContainsString('demo mode', strtolower($text));
            self::assertStringNotContainsString('provider setup', strtolower($text));
            if ('api_session' === $message->getTopic()) {
                $summary = $message;
            }
        }
        self::assertInstanceOf(Message::class, $summary);
        self::assertSame('[Session log] Make three slides about Q3', $summary->getText());
    }

    public function testToolResultJsonIsNotStoredAsTheUserTurn(): void
    {
        $this->aiFacade->method('chat')->willReturn(['content' => 'Slides are ready.', 'usage' => []]);

        $stored = [];
        $this->em->method('persist')->willReturnCallback(function (object $entity) use (&$stored): void {
            self::assignId($entity);
            if ($entity instanceof Message) {
                $stored[] = $entity;
            }
        });

        $this->record(
            '{"type":"tool_result","tool_use_id":"toolu_1","content":"# SKILL.md"}',
            'Created the slides.',
        );

        self::assertNotEmpty($stored);
        $assistant = null;
        foreach ($stored as $message) {
            $text = (string) $message->getText();
            self::assertStringNotContainsString('tool_result', $text);
            self::assertStringNotContainsString('SKILL.md', $text);
            if ('IN' === $message->getDirection()) {
                self::fail('A tool result must not become a user message.');
            }
            if ('OUT' === $message->getDirection() && 'CHAT' === $message->getTopic()) {
                $assistant = $message;
            }
        }
        self::assertInstanceOf(Message::class, $assistant);
        self::assertSame('Created the slides.', $assistant->getText());
    }

    public function testSideRequestIsNotStored(): void
    {
        $this->em->expects($this->never())->method('persist');

        $this->record(
            'Please write a 5 word title in the predominant language of this conversation.',
            'Q3 slide deck',
        );
    }

    public function testAttributionReminderIsStrippedFromTheStoredTurn(): void
    {
        $this->aiFacade->method('chat')->willReturn(['content' => 'Done.', 'usage' => []]);

        $stored = [];
        $this->em->method('persist')->willReturnCallback(function (object $entity) use (&$stored): void {
            self::assignId($entity);
            if ($entity instanceof Message) {
                $stored[] = $entity;
            }
        });

        $this->record(
            "Attribution for git commits and pull requests you create from here on:\nCo-Authored-By: Claude <noreply@anthropic.com>\n\nAdd a dark mode toggle.",
            'Added the toggle.',
        );

        $request = null;
        foreach ($stored as $message) {
            if ('IN' === $message->getDirection() && 'CHAT' === $message->getTopic()) {
                $request = $message;
            }
            self::assertStringNotContainsString('Co-Authored-By', (string) $message->getText());
            self::assertStringNotContainsString('Attribution for git', (string) $message->getText());
        }
        self::assertInstanceOf(Message::class, $request);
        self::assertSame('Add a dark mode toggle.', $request->getText());
    }

    private function useSummaryProvider(string $provider, ?string $model): void
    {
        $modelConfigService = $this->createMock(ModelConfigService::class);
        $modelConfigService->method('getSummaryModelConfig')->willReturn([
            'provider' => $provider,
            'model' => $model,
            'model_id' => 42,
        ]);

        $this->service = new ApiSessionSummaryService(
            $this->aiFacade,
            $modelConfigService,
            $this->rateLimitService,
            new ApiSessionStates($this->cache, new LockFactory(new InMemoryStore())),
            new ApiSessionChats($this->em, $this->chats, $this->messages, $this->clock),
            $this->users,
            new NullLogger(),
        );
    }

    private function record(string $requestExcerpt, string $responseExcerpt, string $client = 'claude-code'): void
    {
        $this->service->record(
            self::USER_ID,
            self::SESSION_KEY,
            $client,
            'claude-sonnet-4-20250514',
            $requestExcerpt,
            $responseExcerpt,
        );
    }

    private function recordWithUserLanguage(string $language, string $requestExcerpt, string $responseExcerpt): void
    {
        $this->user->setUserDetails(['language' => $language]);
        $this->record($requestExcerpt, $responseExcerpt);
    }

    private function stateKey(): string
    {
        return 'api_session_summary.'.hash('sha256', self::USER_ID.'|'.self::SESSION_KEY);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function seedState(array $state): void
    {
        $item = $this->cache->getItem($this->stateKey());
        $item->set($state);
        $this->cache->save($item);
    }

    /**
     * @return array<string, mixed>
     */
    private function readState(): array
    {
        $item = $this->cache->getItem($this->stateKey());
        $this->assertTrue($item->isHit(), 'expected session state in cache');

        $state = $item->get();
        $this->assertIsArray($state);

        return $state;
    }
}
