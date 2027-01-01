<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Assistant;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Repository\ApiKeyRepository;
use App\Security\ApiKeyScope;
use App\Service\ApiKey\ManualApiKeyService;
use App\Service\Office\Assistant\EditorAssistantKey;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class EditorAssistantKeyTest extends TestCase
{
    /** @var list<ApiKey> */
    private array $held = [];
    private int $activeKeys = 0;

    public function testTheFirstDocumentMakesTheKeyAndTheNextOnesUseIt(): void
    {
        $this->held = [$this->key([ApiKeyScope::API]), $this->key([ApiKeyScope::OFFICE_ASSISTANT, ApiKeyScope::API])];

        $first = $this->keys()->of($this->user());

        self::assertStringStartsWith('sk_', (string) $first);
        self::assertSame($first, $this->keys()->of($this->user()));
        self::assertCount(3, $this->held, 'one key for the account, however many documents');
        self::assertSame(['Collabora editor', ['office:assistant'], 'active'], [$this->held[2]->getName(), $this->held[2]->getScopes(), $this->held[2]->getStatus()]);
    }

    public function testAPausedKeyStaysPausedAndNoOtherIsMade(): void
    {
        $this->held = [$this->key([ApiKeyScope::OFFICE_ASSISTANT], 'inactive')];

        self::assertNull($this->keys()->of($this->user()));
        self::assertCount(1, $this->held);

        $this->held[] = $this->key([ApiKeyScope::OFFICE_ASSISTANT], 'active', 'sk_second');
        self::assertSame('sk_second', $this->keys()->of($this->user()));
    }

    public function testAnAccountFullOfKeysOpensTheEditorWithoutTheAssistant(): void
    {
        $this->activeKeys = ManualApiKeyService::MAX_ACTIVE_KEYS;

        self::assertNull($this->keys()->of($this->user()));
        self::assertSame([], $this->held);
    }

    private function keys(): EditorAssistantKey
    {
        $repository = $this->createStub(ApiKeyRepository::class);
        $repository->method('findByOwner')->willReturnCallback(fn (): array => $this->held);
        $repository->method('countActiveByOwner')->willReturnCallback(fn (): int => $this->activeKeys);
        $repository->method('save')->willReturnCallback(function (ApiKey $key): void {
            $this->held[] = $key;
        });

        return new EditorAssistantKey($repository, new ManualApiKeyService($repository), new LockFactory(new InMemoryStore()), new NullLogger());
    }

    /** @param list<string> $scopes */
    private function key(array $scopes, string $status = 'active', string $secret = 'sk_other'): ApiKey
    {
        return (new ApiKey())->setScopes($scopes)->setStatus($status)->setKey($secret);
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(4);

        return $user;
    }
}
