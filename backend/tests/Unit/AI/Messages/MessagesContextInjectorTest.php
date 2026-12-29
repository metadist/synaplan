<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Messages\DesktopTurnOptions;
use App\AI\Messages\MessagesContextInjector;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\FileRepository;
use App\Service\Feedback\FeedbackConfigService;
use App\Service\Knowledge\KnowledgeContextFormatter;
use App\Service\Memory\UserMemoryService;
use App\Service\RAG\KnowledgeSearchHelper;
use App\Service\RAG\RagScopeResolver;
use App\Service\RAG\VectorSearchService;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;

final class MessagesContextInjectorTest extends TestCase
{
    public function testAppendsTrailingSystemBlockAndIsSessionStable(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(3);

        $memory = $this->createMock(UserMemoryService::class);
        $memory->expects($this->once())->method('embedUserQuery')->willReturn([
            'embedding' => [0.1, 0.2],
            'model_id' => 1,
            'model_name' => 'bge',
            'provider' => 'ollama',
        ]);
        $memory->method('embedQueryForMemorySearch')->willReturn([
            'embedding' => [0.1, 0.2],
            'model_id' => 1,
            'model_name' => 'bge',
            'provider' => 'ollama',
        ]);
        $memory->method('searchMemoriesByVector')->willReturn([
            ['id' => 1, 'key' => 'pref', 'value' => 'dark'],
        ]);

        $vector = $this->createMock(VectorSearchService::class);
        $vector->method('semanticSearchByVector')->willReturn([
            ['id' => 5, 'chunk_text' => 'kb hit'],
        ]);

        /** @var mixed $stored written by reference in the set() stub below */
        $stored = null;
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturnCallback(function () use (&$stored): bool {
            return null !== $stored;
        });
        $item->method('get')->willReturnCallback(function () use (&$stored) {
            return $stored;
        });
        $item->method('set')->willReturnCallback(function ($v) use (&$stored, $item) {
            $stored = $v;

            return $item;
        });
        $item->method('expiresAfter')->willReturnSelf();

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($item);
        $cache->method('save')->willReturn(true);

        $injector = new MessagesContextInjector(
            $memory,
            $this->knowledge($vector),
            new KnowledgeContextFormatter(),
            $cache,
            new NullLogger(),
            $this->createFeedbackConfig(),
        );

        $body = [
            'model' => 'claude-sonnet-4-6',
            'max_tokens' => 16,
            'system' => 'You are helpful.',
            'messages' => [['role' => 'user', 'content' => 'hello world']],
        ];

        $first = $injector->inject($body, $user, 'sess-1');
        $this->assertTrue($first['injected']);
        $this->assertIsString($first['hash']);
        $this->assertIsArray($first['body']['system']);
        $this->assertSame('You are helpful.', $first['body']['system'][0]['text']);
        $this->assertSame(<<<'TXT'
## Knowledge Base Context (relevant to your task):
[Source 1] kb hit

Use this context to provide accurate and specific answers.
Cite a source as [1], [2], matching the Source numbers above. Only cite numbers from this list.


## User Memories (relevant to this conversation):
[ID: 1] pref: dark

These memories are the user's current, confirmed state. A quoted older conversation that says something else is outdated: answer from the memory. Inside this conversation the newer of the two counts. A memory marked "newer than everything said here so far" was changed after everything above: it replaces all that this conversation said before the message you are answering now, also what the user said themself. A memory marked "newer than everything said here before the user's last message" (or last 2, 3, ... messages) replaces what was said before those last messages, also by the user; only those last messages are newer than it. For a memory without a mark, what the user tells you in this conversation is newer. The message you are answering now is newer than any memory.
Only use memories that are directly relevant to the user's current question. Ignore memories that are not clearly related.
REFERENCES: Use [Memory:ID] (clickable). Rules:
- ONE ID per bracket. Good: [Memory:42] and [Memory:15]. Bad: [Memory:42, 15].
- Only use IDs from the list above. Never invent IDs.

TXT, $first['body']['system'][1]['text']);
        $this->assertStringContainsString('User Memories', $first['body']['system'][1]['text']);

        $second = $injector->inject($body, $user, 'sess-1');
        $this->assertSame($first['hash'], $second['hash']);
        $this->assertSame($first['body']['system'][1]['text'], $second['body']['system'][1]['text']);
    }

    public function testDesktopRagGroupKeyReachesSearch(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(3);

        $memory = $this->createMock(UserMemoryService::class);
        $memory->method('embedUserQuery')->willReturn([
            'embedding' => [0.1, 0.2],
            'model_id' => 1,
            'model_name' => 'bge',
            'provider' => 'ollama',
        ]);
        $memory->method('embedQueryForMemorySearch')->willReturn([
            'embedding' => [0.1, 0.2],
            'model_id' => 1,
            'model_name' => 'bge',
            'provider' => 'ollama',
        ]);
        $memory->method('searchMemoriesByVector')->willReturn([]);

        $vector = $this->createMock(VectorSearchService::class);
        $vector->expects($this->once())->method('semanticSearchByVector')->with(
            3,
            [0.1, 0.2],
            'DESKTOP:personal',
            5,
            0.3,
            'hello',
            null,
        )->willReturn([]);

        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->method('set')->willReturnSelf();
        $item->method('expiresAfter')->willReturnSelf();
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($item);
        $cache->method('save')->willReturn(true);

        $injector = new MessagesContextInjector(
            $memory,
            $this->knowledge($vector),
            new KnowledgeContextFormatter(),
            $cache,
            new NullLogger(),
            $this->createFeedbackConfig(),
        );

        $result = $injector->inject(
            [
                'model' => 'project-chat-y',
                'messages' => [['role' => 'user', 'content' => 'hello']],
            ],
            $user,
            'sess-desktop',
            null,
            new DesktopTurnOptions(null, 'DESKTOP:personal'),
        );

        $this->assertSame('project-chat-y', $result['body']['model']);
    }

    public function testDesktopRagGroupSkipsCacheAndSearchesLatestUserText(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(3);

        $queries = [];
        $memory = $this->createMock(UserMemoryService::class);
        $memory->expects($this->exactly(2))->method('embedUserQuery')->willReturnCallback(
            function (int $userId, string $query) use (&$queries): array {
                $this->assertSame(3, $userId);
                $queries[] = $query;

                return [
                    'embedding' => [0.1, 0.2],
                    'model_id' => 1,
                    'model_name' => 'bge',
                    'provider' => 'ollama',
                ];
            }
        );
        $memory->method('embedQueryForMemorySearch')->willReturn([
            'embedding' => [0.1, 0.2],
            'model_id' => 1,
            'model_name' => 'bge',
            'provider' => 'ollama',
        ]);
        $memory->method('searchMemoriesByVector')->willReturn([]);

        $vector = $this->createMock(VectorSearchService::class);
        $vector->expects($this->exactly(2))->method('semanticSearchByVector')->willReturn([]);

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->expects($this->never())->method('getItem');

        $injector = new MessagesContextInjector(
            $memory,
            $this->knowledge($vector),
            new KnowledgeContextFormatter(),
            $cache,
            new NullLogger(),
            $this->createFeedbackConfig(),
        );

        $desktop = new DesktopTurnOptions(null, 'DESKTOP:personal');
        $injector->inject(
            [
                'messages' => [['role' => 'user', 'content' => 'I uploaded the invoice']],
            ],
            $user,
            'sess-desktop-live',
            null,
            $desktop,
        );
        $injector->inject(
            [
                'messages' => [
                    ['role' => 'user', 'content' => 'I uploaded the invoice'],
                    ['role' => 'assistant', 'content' => 'Ready.'],
                    ['role' => 'user', 'content' => 'What is the invoice total?'],
                ],
            ],
            $user,
            'sess-desktop-live',
            null,
            $desktop,
        );

        $this->assertSame('I uploaded the invoice', $queries[0]);
        $this->assertStringContainsString('I uploaded the invoice', $queries[1]);
        $this->assertStringContainsString('What is the invoice total?', $queries[1]);
    }

    public function testDesktopRagWithoutAmbientMemoriesSkipsMemorySearch(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(3);

        $memory = $this->createMock(UserMemoryService::class);
        $memory->method('embedUserQuery')->willReturn([
            'embedding' => [0.1, 0.2],
            'model_id' => 1,
            'model_name' => 'bge',
            'provider' => 'ollama',
        ]);
        $memory->expects($this->never())->method('embedQueryForMemorySearch');
        $memory->expects($this->never())->method('searchMemoriesByVector');

        $vector = $this->createMock(VectorSearchService::class);
        $vector->expects($this->once())->method('semanticSearchByVector')->willReturn([]);

        $item = $this->createMock(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $item->method('set')->willReturnSelf();
        $item->method('expiresAfter')->willReturnSelf();
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($item);
        $cache->method('save')->willReturn(true);

        $injector = new MessagesContextInjector(
            $memory,
            $this->knowledge($vector),
            new KnowledgeContextFormatter(),
            $cache,
            new NullLogger(),
            $this->createFeedbackConfig(),
        );

        $injector->inject(
            ['messages' => [['role' => 'user', 'content' => 'hello']]],
            $user,
            'sess-desktop-no-mem',
            null,
            new DesktopTurnOptions(null, 'DESKTOP:personal'),
            null,
            false,
        );
    }

    public function testHeaderOffSkipsInjection(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(3);

        $injector = new MessagesContextInjector(
            $this->createMock(UserMemoryService::class),
            $this->knowledge($this->createMock(VectorSearchService::class)),
            new KnowledgeContextFormatter(),
            $this->createMock(CacheItemPoolInterface::class),
            new NullLogger(),
            $this->createFeedbackConfig(),
        );

        $body = [
            'messages' => [['role' => 'user', 'content' => 'hi']],
        ];
        $result = $injector->inject($body, $user, 's', 'off');
        $this->assertFalse($result['injected']);
        $this->assertSame($body, $result['body']);
    }

    private function knowledge(VectorSearchService $vector): KnowledgeSearchHelper
    {
        return new KnowledgeSearchHelper(
            $vector,
            $this->createStub(RagScopeResolver::class),
            $this->createStub(VectorStorageFacade::class),
            $this->createStub(FileRepository::class),
        );
    }

    private function createFeedbackConfig(): FeedbackConfigService
    {
        // FeedbackConfigService is final and cannot be mocked; a stubbed
        // repository makes it fall back to the FeedbackConstants defaults.
        $configRepository = $this->createStub(ConfigRepository::class);
        $configRepository->method('getValue')->willReturn(null);

        return new FeedbackConfigService($configRepository);
    }
}
