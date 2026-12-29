<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\ConfigRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Incognito\IncognitoSessions;
use App\Service\Chat\Loop\ChatLoopConfig;
use App\Service\Chat\Loop\ChatLoopGate;
use App\Service\Chat\Loop\ChatLoopScopes;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Chat\Loop\ResolvingChatRunWorld;
use App\Service\Project\ProjectChatScope;
use App\Tests\Support\ChatOfOnePerson;
use App\Tests\Unit\Service\Run\MemoryRunKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * "Use saved memories and knowledge" of an incognito chat reaches every unit
 * of its run: the first call reads it from the turn, every later unit from
 * the run (confirmed 2026-12-17: an incognito chat reads, but stores nothing).
 */
final class IncognitoSavedContextTest extends TestCase
{
    private const USER_ID = 7;

    private IncognitoSessions $sessions;
    private User $user;
    private string $session;

    protected function setUp(): void
    {
        $this->sessions = new IncognitoSessions(new MemoryRunKeys(new MockClock('2026-12-17 09:00:00')));
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $user->method('isActive')->willReturn(true);
        $this->user = $user;
        $this->session = str_repeat('d', 64);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function switches(): iterable
    {
        yield 'left on' => [[], true];
        yield 'turned off' => [['disable_memories' => true, 'disable_knowledge' => true], false];
        yield 'memories off alone' => [['disable_memories' => true], false];
        yield 'knowledge off alone' => [['disable_knowledge' => true], false];
    }

    /**
     * @param array<string, mixed> $switch
     */
    #[DataProvider('switches')]
    public function testTheFirstCallReadsTheSwitchFromTheTurn(array $switch, bool $on): void
    {
        $scopes = new ChatLoopScopes($this->createStub(UserRepository::class), $this->createStub(ProjectChatScope::class), $this->sessions, ChatOfOnePerson::writers(), ChatOfOnePerson::shared());
        $message = (new Message())->setUserId(self::USER_ID)->setText('What did the landlord write?')->setDirection('IN');

        $scope = $scopes->forTurn($message, $this->user, ['incognito' => true, ChatLoopGate::INCOGNITO_SESSION => $this->session, ...$switch]);

        self::assertInstanceOf(ChatRunScope::class, $scope);
        self::assertSame($this->session, $scope->incognito);
        self::assertSame($on, $scope->readsSaved());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testEveryLaterUnitReadsTheSwitchFromTheRun(bool $on): void
    {
        $this->sessions->keepAlive(self::USER_ID, $this->session);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->user);
        $world = new ResolvingChatRunWorld($users, $this->createStub(ChatRepository::class), $this->createStub(ProjectChatScope::class), new ChatLoopConfig($this->createStub(ConfigRepository::class), '1'), $this->sessions, $this->createStub(MessageMetaRepository::class), ChatOfOnePerson::writers(), ChatOfOnePerson::shared());
        $state = new ChatRunState('01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', self::USER_ID, 0, null, null, null, 'en', '', [], 1);
        $state->incognito = $this->session;
        $state->savedContext = $on;

        $scope = $world->resolve($state);

        self::assertInstanceOf(ChatRunScope::class, $scope);
        self::assertSame($on, $scope->readsSaved());
    }
}
