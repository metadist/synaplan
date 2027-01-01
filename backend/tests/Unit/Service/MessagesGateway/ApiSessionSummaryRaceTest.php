<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\MessagesGateway;

use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\UserRepository;
use App\Service\MessagesGateway\ApiSessionStates;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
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
    private ?User $user;
    /** @var array<int, Chat> */
    private array $chats = [];
    /** @var list<Message> */
    private array $messages = [];
    /** @var list<\Closure(): void> what happens during the first, second … answer of the model */
    private array $meanwhile = [];
    /** @var list<array{string, string}> which model was asked what */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($this->user, self::USER_ID);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(fn (): ?User => $this->user);
        $users->method('exists')->willReturnCallback(fn (): bool => null !== $this->user);
        $messages = $this->createStub(EntityRepository::class);
        $messages->method('findOneBy')->willReturnCallback(
            fn (array $by): ?Message => array_find($this->messages, static fn (Message $message): bool => 'api_session' === $message->getTopic() && $message->getChatId() === $by['chatId'])
        );
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($messages);
        $em->method('persist')->willReturnCallback($this->keep(...));
        $chats = $this->createStub(ChatRepository::class);
        $chats->method('find')->willReturnCallback(fn (int $id): ?Chat => $this->chats[$id] ?? null);
        $chats->method('isDeleted')->willReturnCallback(fn (int $id): bool => !isset($this->chats[$id]));
        $models = $this->createStub(ModelConfigService::class);
        $models->method('getSummaryModelConfig')->willReturn(['provider' => 'groq', 'model' => 'test-summary-model', 'model_id' => 42]);
        $models->method('getModelName')->willReturnMap([[77, 'z-ai/glm-5.3'], [78, 'llama-4']]);
        $models->method('getProviderForModel')->willReturnMap([[77, 'tensorx'], [78, 'groq']]);
        $ai = $this->createStub(AiFacade::class);
        $ai->method('chat')->willReturnCallback(function (array $messages, int $userId, array $options): array {
            $this->asked[] = [$options['model'], (string) $messages[1]['content']];
            $number = \count($this->asked);
            (array_shift($this->meanwhile) ?? static fn (): null => null)();

            return ['content' => 'Summary '.$number.'.', 'usage' => []];
        });
        $this->cache = new ArrayAdapter();
        $this->states = new ApiSessionStates($this->cache);
        $this->service = new ApiSessionSummaryService($ai, $models, $this->createStub(RateLimitService::class), $em, $this->states, $chats, $users, new LockFactory(new InMemoryStore()), new NullLogger());
    }

    /** Such a request neither waits for the model nor gets lost. */
    public function testARequestThatComesMeanwhileWaitsForTheNextSummary(): void
    {
        $this->meanwhile = [function (): void {
            $this->record('Second task');
            $this->record('Third task');
        }];

        $this->record('First task');

        self::assertSame(['Summary 1.', 2], [$this->state()['summary'], $this->state()['countSinceRefresh']]);
        self::assertSame(['Second task', 'Third task'], $this->waiting());
        self::assertSame(['First task'], $this->requests());

        $this->change(['lastRefreshAt' => time() - 3600]);
        $this->record('Fourth task');

        self::assertSame(['First task', 'Second task', 'Third task', 'Fourth task'], $this->requests());
        self::assertSame(['Summary 2.', []], [$this->state()['summary'], $this->waiting()]);
        self::assertCount(1, $this->chats);
    }

    /** No other request has to come for them, and each is summed up by its own model. */
    public function testTheWorkerGoesOnWithWhatBecameDueMeanwhile(): void
    {
        $this->meanwhile = [function (): void {
            foreach (range(2, 6) as $number) {
                $this->record('Task '.$number, model: 78);
            }
        }];

        $this->record('Task 1', model: 77);

        self::assertSame(['z-ai/glm-5.3', 'llama-4'], array_column($this->asked, 0));
        self::assertStringNotContainsString('Task 1', $this->asked[1][1]);
        self::assertSame(array_map(static fn (int $number): string => 'Task '.$number, range(1, 6)), $this->requests());
        self::assertSame([[], 0, null], [$this->waiting(), $this->state()['countSinceRefresh'], $this->state()['turn']]);
        self::assertSame('[Session log] Summary 1. Summary 2.', $this->inOrder()[\count($this->messages) - 1]->getText(), 'the summary stays last');
        self::assertCount(1, $this->chats);
    }

    /** A model reads only so much at once. The chat gets everything all the same. */
    public function testManyLongRequestsMeanwhileAreAllKept(): void
    {
        $long = static fn (int $number): string => 'Task '.$number.' '.str_repeat('x', 1480);
        $this->meanwhile = [function () use ($long): void {
            foreach (range(2, 31) as $number) {
                $this->record($long($number), answer: str_repeat('y', 1500));
            }
        }];

        $this->record('Task 1');

        self::assertSame(['Task 1', ...array_map($long, range(2, 31))], $this->requests());
        self::assertSame([], $this->waiting());
        self::assertLessThan(9000, mb_strlen($this->asked[1][1]));
        self::assertStringContainsString('Task 31 ', $this->asked[1][1]);
        self::assertStringNotContainsString('Task 2 ', $this->asked[1][1]);
    }

    /** Both would otherwise write the same turns, the second one into a chat of its own. */
    public function testASummaryThatComesTooLateChangesNothing(): void
    {
        $this->meanwhile = [function (): void {
            $this->change(['turn' => ['until' => time()] + $this->state()['turn']]);
            $this->record('Second task');
        }];

        $this->record('First task');

        self::assertCount(2, $this->asked);
        self::assertStringContainsString('First task', $this->asked[1][1], 'the other worker found what this one had remembered');
        self::assertSame(['First task', 'Second task'], $this->requests());
        self::assertCount(1, $this->chats);
        self::assertSame(['Summary 2.', []], [$this->state()['summary'], $this->waiting()]);
    }

    /** The queue hands a command out again when its worker died, or when it took very long. */
    public function testACommandThatComesAgainIsWrittenOnce(): void
    {
        $this->meanwhile = [fn () => $this->record('First task', command: 'a')];

        $this->record('First task', command: 'a');
        $this->record('First task', command: 'a');

        self::assertCount(2, $this->asked, 'the second worker did not wait for the one that may be dead');
        self::assertSame(['First task'], $this->requests());
        self::assertSame(['Summary 2.', []], [$this->state()['summary'], $this->waiting()]);
        self::assertCount(1, $this->chats);

        $this->record('First task', command: 'b');
        self::assertSame(['First task'], $this->waiting(), 'a person may ask the same twice');
    }

    public function testASessionThatGoesOnWithoutItsChatKeepsNothingOfIt(): void
    {
        $this->record('The secret plan');
        $chatId = (int) $this->state()['chatId'];
        $this->change(['lastRefreshAt' => time() - 3600]);
        $this->messages = [];
        $this->meanwhile = [function () use ($chatId): void {
            unset($this->chats[$chatId]);
            $this->states->forgetChats([$chatId]);
            $this->record('Something new');
        }];

        $this->record('More of the secret plan');

        self::assertSame(['Something new'], $this->requests());
        self::assertStringNotContainsString('secret', $this->asked[2][1]);
        self::assertSame(['Summary 3.', []], [$this->state()['summary'], $this->waiting()]);
        self::assertSame([$this->state()['chatId']], array_keys($this->chats));
    }

    /** Nothing would clear it away: the account has no chat any more that leads to it. */
    public function testNothingIsKeptForADeletedAccount(): void
    {
        $this->user = null;

        $this->record('First task');

        self::assertSame([], $this->cache->getValues());
        self::assertSame([], $this->asked);
    }

    public function testAnAccountDeletedMeanwhileGetsNoChat(): void
    {
        $this->meanwhile = [function (): void {
            $this->user = null;
        }];

        $this->record('First task');

        self::assertSame([[], []], [$this->chats, $this->messages]);
        self::assertSame(ApiSessionStates::EMPTY, $this->state());
    }

    public function testAFailureInTheDatabaseGivesTheTurnBack(): void
    {
        $this->meanwhile = [function (): void {
            $this->messages[] = $broken = $this->createStub(Message::class);
            $broken->method('getTopic')->willThrowException(new \RuntimeException('database down'));
        }];
        try {
            $this->record('First task');
            self::fail('The failure is for the caller to log.');
        } catch (\RuntimeException) {
        }
        self::assertSame([null, ['First task']], [$this->state()['turn'], $this->waiting()]);

        $this->messages = [];
        $this->record('Second task');

        self::assertSame(['First task', 'Second task'], $this->requests());
    }

    private function record(string $request, ?int $model = null, ?string $command = null, string $answer = 'Done.'): void
    {
        $this->service->record(self::USER_ID, self::SESSION_KEY, 'kilo-code', 'model-'.$model, $request, $answer, summaryModelId: $model, commandId: $command);
    }

    private function keep(object $entity): void
    {
        new \ReflectionProperty($entity, 'id')->setValue($entity, \count($this->chats) + \count($this->messages) + 1);
        if ($entity instanceof Chat) {
            $this->chats[(int) $entity->getId()] = $entity;
        } elseif ($entity instanceof Message) {
            $this->messages[] = $entity;
        }
    }

    /** @return list<Message> as a chat shows them */
    private function inOrder(): array
    {
        $messages = $this->messages;
        usort($messages, static fn (Message $a, Message $b): int => $a->getUnixTimestamp() <=> $b->getUnixTimestamp());

        return $messages;
    }

    /** @return list<string> the requests in the chat */
    private function requests(): array
    {
        $requests = array_filter($this->inOrder(), static fn (Message $message): bool => 'IN' === $message->getDirection());

        return array_values(array_map(static fn (Message $message): string => (string) $message->getText(), $requests));
    }

    /** @return list<string> the requests that are not in the chat yet */
    private function waiting(): array
    {
        return array_map(static fn (array $entry): string => substr((string) strtok($entry['text'], "\n"), 9), $this->state()['pending']);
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
