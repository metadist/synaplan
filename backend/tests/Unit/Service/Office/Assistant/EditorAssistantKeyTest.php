<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Assistant;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Repository\ApiKeyRepository;
use App\Security\ApiKeyScope;
use App\Service\ApiKey\ManualApiKeyService;
use App\Service\Office\Assistant\EditorAssistantKey;
use App\Service\Office\Assistant\EditorAssistantSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class EditorAssistantKeyTest extends TestCase
{
    /** @var list<ApiKey> */
    private array $held = [];
    private int $activeKeys = 0;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    public function testTheFirstDocumentMakesTheKeyAndTheNextOnesUseIt(): void
    {
        $this->held = [$this->key([ApiKeyScope::API]), $this->key([ApiKeyScope::OFFICE_ASSISTANT, ApiKeyScope::API])];

        self::assertTrue($this->keys()->open($this->user()));
        $first = $this->keys()->current($this->user());

        self::assertStringStartsWith('sk_', (string) $first);
        self::assertTrue($this->keys()->open($this->user()));
        self::assertSame($first, $this->keys()->current($this->user()));
        self::assertCount(3, $this->held, 'one key for the account, however many documents');
        self::assertSame(['Collabora editor', ['office:assistant'], 'active'], [$this->held[2]->getName(), $this->held[2]->getScopes(), $this->held[2]->getStatus()]);
    }

    /** The editor asks with an access token out of an address. It reads the key and never makes one. */
    public function testTheEditorsQuestionNeverMakesAKey(): void
    {
        self::assertNull($this->keys()->current($this->user()));
        self::assertSame([], $this->held);

        $this->keys()->open($this->user());
        $this->held = [];

        self::assertNull($this->keys()->current($this->user()), 'the person deleted it');
        self::assertSame([], $this->held, 'and only their own page brings a new one');
    }

    public function testTheKeyIsGivenOutOnlyWhileADocumentIsOpen(): void
    {
        $this->keys()->open($this->user());
        self::assertNotNull($this->keys()->current($this->user()));

        $this->cache->clear();

        self::assertNull($this->keys()->current($this->user()));
        self::assertFalse((new EditorAssistantSession($this->cache))->isOpen(4));
    }

    public function testAKeyFromAnEarlierDayIsReplacedWhenEditingStartsAgain(): void
    {
        $this->held = [$this->key([ApiKeyScope::OFFICE_ASSISTANT], 'active', 'sk_yesterday')->setCreated(time() - 86400)];

        self::assertTrue($this->keys()->open($this->user()));

        self::assertCount(1, $this->held);
        self::assertNotSame('sk_yesterday', $this->keys()->current($this->user()));
        self::assertStringStartsWith('sk_', (string) $this->keys()->current($this->user()));
    }

    /** Another tab still works with it: replacing it would cut that one off. */
    public function testAnOldKeyStaysWhileADocumentIsStillOpen(): void
    {
        $this->held = [$this->key([ApiKeyScope::OFFICE_ASSISTANT], 'active', 'sk_yesterday')->setCreated(time() - 86400)];
        (new EditorAssistantSession($this->cache))->keepOpen(4);

        self::assertTrue($this->keys()->open($this->user()));

        self::assertSame('sk_yesterday', $this->keys()->current($this->user()));
    }

    public function testAKeyOfTodayStaysWhenEditingStartsAgain(): void
    {
        $this->held = [$this->key([ApiKeyScope::OFFICE_ASSISTANT], 'active', 'sk_this_morning')->setCreated(time() - 3600)];

        self::assertTrue($this->keys()->open($this->user()));

        self::assertSame('sk_this_morning', $this->keys()->current($this->user()));
    }

    public function testAPausedKeyStaysPausedAndNoOtherIsMade(): void
    {
        $this->held = [$this->key([ApiKeyScope::OFFICE_ASSISTANT], 'inactive')];

        self::assertFalse($this->keys()->open($this->user()));
        self::assertNull($this->keys()->current($this->user()));
        self::assertCount(1, $this->held);
        self::assertFalse((new EditorAssistantSession($this->cache))->isOpen(4));

        $this->held[] = $this->key([ApiKeyScope::OFFICE_ASSISTANT], 'active', 'sk_second');
        self::assertTrue($this->keys()->open($this->user()));
        self::assertSame('sk_second', $this->keys()->current($this->user()));
    }

    public function testAnAccountFullOfKeysOpensTheEditorWithoutTheAssistant(): void
    {
        $this->activeKeys = ManualApiKeyService::MAX_ACTIVE_KEYS;

        self::assertFalse($this->keys()->open($this->user()));
        self::assertSame([], $this->held);
        self::assertFalse((new EditorAssistantSession($this->cache))->isOpen(4));
    }

    private function keys(): EditorAssistantKey
    {
        $repository = $this->createStub(ApiKeyRepository::class);
        $repository->method('findByOwner')->willReturnCallback(fn (): array => $this->held);
        $repository->method('countActiveByOwner')->willReturnCallback(fn (): int => $this->activeKeys);
        $repository->method('save')->willReturnCallback(function (ApiKey $key): void {
            $this->held[] = $key;
        });
        $repository->method('remove')->willReturnCallback(function (ApiKey $key): void {
            $this->held = array_values(array_filter($this->held, static fn (ApiKey $held): bool => $held !== $key));
        });

        return new EditorAssistantKey($repository, new ManualApiKeyService($repository), new EditorAssistantSession($this->cache), new LockFactory(new InMemoryStore()), new NullLogger());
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
