<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Messages;

use App\AI\Credential\UserProviderKeyResolver;
use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\MessagesContextInjector;
use App\AI\Messages\MessagesGateway;
use App\AI\Messages\MessagesModelResolver;
use App\AI\Messages\MessagesUsage;
use App\AI\Messages\Tools\AnalyzeImageTool;
use App\AI\Messages\Tools\GatewayOwnedDeps;
use App\AI\Messages\Tools\GatewayToolCatalog;
use App\AI\Messages\Tools\GatewayToolLoop;
use App\AI\Messages\Tools\NativeToolRegistry;
use App\AI\Messages\Tools\WebFetchPolicy;
use App\AI\Messages\Tools\WebFetchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\AI\Messages\Translator\AnthropicPassthroughTranslator;
use App\AI\Messages\Vision\VisionPolicy;
use App\Entity\User;
use App\Repository\McpServerConfigRepository;
use App\Repository\ModelRepository;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpToolRegistry;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\RateLimitService;
use App\Service\Usage\RecordedUsage;
use App\Service\Vision\VisionModelResolver;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The prepared turn says whether its stream carries activity events. A turn
 * that says nothing streams what it always streamed.
 *
 * @phpstan-type Event array{event: string, data: array<string, mixed>}
 */
final class MessagesGatewayActivityTest extends TestCase
{
    public function testATurnThatSaysNothingStreamsNoActivity(): void
    {
        $unasked = $this->streamed(null);

        self::assertNotContains('synaplan_activity', array_column($unasked, 'event'));
        self::assertSame($unasked, $this->streamed(false));
    }

    public function testATurnThatAsksIsToldAboutTheSearch(): void
    {
        $told = $this->streamed(true);

        self::assertSame([
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'start', 'detail' => 'current Node LTS'],
            ['type' => 'synaplan_activity', 'tool' => 'web_search', 'phase' => 'end', 'ok' => true],
        ], array_column(
            array_filter($told, static fn (array $event): bool => 'synaplan_activity' === $event['event']),
            'data',
        ));
        self::assertSame(
            $this->streamed(null),
            array_values(array_filter($told, static fn (array $event): bool => 'synaplan_activity' !== $event['event'])),
            'the events are added, nothing else moves',
        );
    }

    /**
     * One web search and the answer, as the gateway streams them.
     *
     * @param bool|null $activity null leaves the key out of the prepared turn
     *
     * @return list<Event>
     */
    private function streamed(?bool $activity): array
    {
        $rounds = 0;
        $translator = $this->createStub(AnthropicPassthroughTranslator::class);
        $translator->method('supports')->willReturn(true);
        $translator->method('stream')->willReturnCallback(
            function (array $body, array $context, callable $emit) use (&$rounds): MessagesUsage {
                ++$rounds;
                if (1 === $rounds) {
                    $this->emitSearch($emit);

                    return new MessagesUsage(8, 4, 0, 0, 'tool_use');
                }
                $this->emitAnswer($emit);

                return new MessagesUsage(12, 2, 0, 0, 'end_turn');
            },
        );

        $prepared = $this->prepared();
        if (null !== $activity) {
            $prepared['activity'] = $activity;
        }

        $events = [];
        $this->gateway($translator)->executeStream($prepared, $this->user(), static function (string|array $chunk) use (&$events): void {
            self::assertIsArray($chunk);
            $events[] = $chunk;
        });
        self::assertSame(2, $rounds);

        return $events;
    }

    private function gateway(AnthropicPassthroughTranslator $translator): MessagesGateway
    {
        $rateLimits = $this->createStub(RateLimitService::class);
        $rateLimits->method('checkCostBudget')->willReturn(['allowed' => true]);
        $rateLimits->method('checkLimit')->willReturn(['allowed' => true, 'remaining' => 10, 'limit' => 100]);
        $rateLimits->method('recordUsage')->willReturn(new RecordedUsage('0', '0', 0, 0, 0));

        $search = $this->createStub(WebSearchTool::class);
        $search->method('execute')->willReturn([
            'text' => "Web Search Results for: \"current Node LTS\"\n\n[1] https://nodejs.org/en",
            'isError' => false,
            'query' => 'current Node LTS',
            'resultCount' => 1,
        ]);

        $loopConfig = $this->createStub(MessagesGatewayConfig::class);
        $loopConfig->method('mcpMaxIterations')->willReturn(8);
        $loopConfig->method('webSearchMaxRounds')->willReturn(4);
        $loopConfig->method('webFetchMaxPerTurn')->willReturn(3);
        $toolLoop = new GatewayToolLoop(
            new McpToolCatalogAdapter($this->createStub(McpToolRegistry::class)),
            new GatewayOwnedDeps(
                $this->createStub(McpClient::class),
                $this->createStub(McpServerConfigRepository::class),
                new NativeToolRegistry($search, $this->createStub(WebFetchTool::class)),
                $this->createStub(AnalyzeImageTool::class),
            ),
            $loopConfig,
            $rateLimits,
            new NullLogger(),
        );

        $config = $this->createStub(MessagesGatewayConfig::class);
        $config->method('isBudgetNoticeEnabled')->willReturn(false);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        return new MessagesGateway(
            $config,
            $this->createStub(MessagesModelResolver::class),
            $this->createStub(ModelRepository::class),
            $this->createStub(VisionModelResolver::class),
            $this->createStub(UserProviderKeyResolver::class),
            $rateLimits,
            $this->createStub(PremiumFeatureGate::class),
            $translator,
            $this->createStub(GatewayToolCatalog::class),
            $toolLoop,
            new WebFetchPolicy(),
            $this->createStub(VisionPolicy::class),
            $this->createStub(MessagesContextInjector::class),
            $this->createStub(CacheItemPoolInterface::class),
            $bus,
            new NullLogger(),
        );
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(5);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function prepared(): array
    {
        return [
            'ok' => true,
            'stream' => true,
            'status' => 200,
            'headers' => [],
            'body' => null,
            'raw_stream' => false,
            'usage' => new MessagesUsage(),
            'key_source' => 'operator',
            'resolved' => [
                'provider' => 'anthropic',
                'providerModelId' => 'chat-model',
                'displayModel' => 'chat-model',
                'model_id' => 1,
                'requested' => 'chat-model',
                'aliased_from' => null,
            ],
            'budget' => ['budget' => 0, 'percent' => 0],
            'session_id' => null,
            'session_key' => 'sess',
            'session_client' => 'test',
            'body_mutated' => false,
            'request_body' => [
                'model' => 'chat-model',
                'max_tokens' => 64,
                'messages' => [['role' => 'user', 'content' => 'Which Node.js is the current LTS?']],
            ],
            'translator_context' => ['api_key' => 'k', 'upstream_url' => 'http://example.test'],
            'tool_loop' => true,
            'tool_catalog' => [
                'tools' => [['name' => 'web_search', 'description' => 'Search the live web', 'input_schema' => ['type' => 'object']]],
                'dispatch' => [
                    'web_search' => ['kind' => GatewayToolCatalog::KIND_NATIVE, 'serverId' => 0, 'tool' => 'web_search', 'annotations' => ['readOnlyHint' => true]],
                ],
                'web_search' => GatewayToolCatalog::WEB_SEARCH_SYNAPLAN,
            ],
            'replaced_server_tools' => [],
            'web_search' => GatewayToolCatalog::WEB_SEARCH_SYNAPLAN,
            'web_fetch' => 'off',
            'vision' => [
                'handling' => 'forward',
                'mode' => 'auto',
                'detail' => 'auto',
                'images_forwarded' => 0,
                'images_omitted' => 0,
            ],
            'context_hash' => null,
            'debug' => false,
        ];
    }

    /**
     * @param callable(string|Event): void $emit
     */
    private function emitSearch(callable $emit): void
    {
        $emit(['event' => 'message_start', 'data' => [
            'type' => 'message_start',
            'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'usage' => ['input_tokens' => 8, 'output_tokens' => 0]],
        ]]);
        $emit(['event' => 'content_block_start', 'data' => [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'web_search', 'input' => []],
        ]]);
        $emit(['event' => 'content_block_delta', 'data' => [
            'type' => 'content_block_delta',
            'index' => 0,
            'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"query":"current Node LTS"}'],
        ]]);
        $emit(['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => 0]]);
        $emit(['event' => 'message_delta', 'data' => [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'tool_use'],
            'usage' => ['output_tokens' => 4],
        ]]);
        $emit(['event' => 'message_stop', 'data' => ['type' => 'message_stop']]);
    }

    /**
     * @param callable(string|Event): void $emit
     */
    private function emitAnswer(callable $emit): void
    {
        $emit(['event' => 'message_start', 'data' => [
            'type' => 'message_start',
            'message' => ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'usage' => ['input_tokens' => 12, 'output_tokens' => 0]],
        ]]);
        $emit(['event' => 'content_block_start', 'data' => [
            'type' => 'content_block_start',
            'index' => 0,
            'content_block' => ['type' => 'text', 'text' => ''],
        ]]);
        $emit(['event' => 'content_block_delta', 'data' => [
            'type' => 'content_block_delta',
            'index' => 0,
            'delta' => ['type' => 'text_delta', 'text' => 'Node.js 24 is the current LTS: https://nodejs.org/en'],
        ]]);
        $emit(['event' => 'content_block_stop', 'data' => ['type' => 'content_block_stop', 'index' => 0]]);
        $emit(['event' => 'message_delta', 'data' => [
            'type' => 'message_delta',
            'delta' => ['stop_reason' => 'end_turn'],
            'usage' => ['output_tokens' => 2],
        ]]);
        $emit(['event' => 'message_stop', 'data' => ['type' => 'message_stop']]);
    }
}
