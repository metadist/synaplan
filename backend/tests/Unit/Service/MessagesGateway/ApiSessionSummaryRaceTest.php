<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\MessagesGateway;

use App\AI\Service\AiFacade;
use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Service\MessagesGateway\ApiSessionStates;
use App\Service\MessagesGateway\ApiSessionSummaryService;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** What other workers do to a session while its model still writes the summary. */
final class ApiSessionSummaryRaceTest extends TestCase
{
    private const USER_ID = 123;
    private const SESSION_KEY = 'session-abc';

    private ApiSessionStates $states;
    private ApiSessionSummaryService $service;
    /** @var array<int, Chat> */
    private array $chats = [];
    /** @var list<Message> */
    private array $messages = [];
    /** @var list<\Closure(): void> what happens during the first, second … answer of the model */
    private array $meanwhile = [];
    /** @var list<string> what the model was asked */
    private array $asked = [];
    /** Lets go of every lock for a summary, as Redis does when its time is over. */
    private \Closure $lapse;

    protected function setUp(): void
    {
        $users = $this->createStub(EntityRepository::class);
        $users->method('find')->willReturn(new User());
        $messages = $this->createStub(EntityRepository::class);
        $messages->method('findOneBy')->willReturnCallback(
            fn (): ?Message => array_find($this->messages, static fn (Message $message): bool => 'api_session' === $message->getTopic())
        );
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => User::class === $class ? $users : $messages);
        $em->method('persist')->willReturnCallback($this->keep(...));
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
        $store = new class extends InMemoryStore {
            /** @var array<string, Key> */
            private array $keys = [];

            public function save(Key $key): void
            {
                parent::save($key);
                $this->keys[(string) $key] = $key;
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                if (!$this->exists($key)) {
                    throw new LockConflictedException();
                }
            }

            public function lapse(): void
            {
                foreach ($this->keys as $name => $key) {
                    if (str_ends_with($name, '.summary')) {
                        $this->delete($key);
                    }
                }
            }
        };
        $this->lapse = $store->lapse(...);
        $this->states = new ApiSessionStates(new ArrayAdapter());
        $this->service = new ApiSessionSummaryService($ai, $models, $this->createStub(RateLimitService::class), $em, $this->states, $chats, new LockFactory($store), new NullLogger());
    }

    /** Such a request neither waits for the model nor gets lost. */
    public function testARequestThatComesMeanwhileWaitsForTheNextSummary(): void
    {
        $this->meanwhile = [function (): void {
            $this->record('Second task');
            $this->record('Third task');
        }];

        $this->record('First task');

        $state = $this->state();
        self::assertSame(['Summary 1.', 2], [$state['summary'], $state['countSinceRefresh']]);
        self::assertSame(["Request: Second task\nResponse: Done.", "Request: Third task\nResponse: Done."], array_column($state['pending'], 'text'));
        self::assertSame(['First task'], $this->requests());

        $this->states->write(self::stateKey(), ['lastRefreshAt' => time() - 3600] + $state);
        $this->record('Fourth task');

        self::assertSame(['First task', 'Second task', 'Third task', 'Fourth task'], $this->requests());
        self::assertSame(['Summary 2.', []], [$this->state()['summary'], $this->state()['pending']]);
        self::assertCount(1, $this->chats);
    }

    /** Both would otherwise write the same turns, the second one into a chat of its own. */
    public function testASummaryThatComesTooLateChangesNothing(): void
    {
        $this->meanwhile = [function (): void {
            ($this->lapse)();
            $this->record('Second task');
        }];

        $this->record('First task');

        self::assertCount(2, $this->asked);
        self::assertStringContainsString('First task', $this->asked[1], 'the other worker found what this one had remembered');
        self::assertSame(['First task', 'Second task'], $this->requests());
        self::assertCount(1, $this->chats);
        self::assertSame(['Summary 2.', []], [$this->state()['summary'], $this->state()['pending']]);
    }

    public function testASessionThatGoesOnWithoutItsChatKeepsNothingOfIt(): void
    {
        $this->record('The secret plan');
        $chatId = (int) $this->state()['chatId'];
        $this->states->write(self::stateKey(), ['lastRefreshAt' => time() - 3600] + $this->state());
        $this->messages = [];
        $this->meanwhile = [function () use ($chatId): void {
            unset($this->chats[$chatId]);
            $this->states->forgetChats([$chatId]);
            $this->record('Something new');
        }];

        $this->record('More of the secret plan');

        self::assertSame(['', null], [$this->state()['summary'], $this->state()['chatId']]);
        self::assertSame(["Request: Something new\nResponse: Done."], array_column($this->state()['pending'], 'text'));
        self::assertSame([], $this->messages);
    }

    private function record(string $request): void
    {
        $this->service->record(self::USER_ID, self::SESSION_KEY, 'kilo-code', 'z-ai/glm-5.3', $request, 'Done.');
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

    /** @return list<string> the requests in the chat, in their order */
    private function requests(): array
    {
        $requests = array_filter($this->messages, static fn (Message $message): bool => 'IN' === $message->getDirection());

        return array_values(array_map(static fn (Message $message): string => (string) $message->getText(), $requests));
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
