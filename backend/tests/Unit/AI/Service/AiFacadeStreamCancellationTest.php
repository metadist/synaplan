<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Service;

use App\AI\Credential\HiggsfieldCredentialResolver;
use App\AI\Exception\ProviderException;
use App\AI\Health\FailureKind;
use App\AI\Health\ModelHealthRecorder;
use App\AI\Interface\ChatProviderInterface;
use App\AI\Provider\AnthropicProvider;
use App\AI\Service\AiFacade;
use App\AI\Service\ProviderRegistry;
use App\AI\Tool\TextToolProtocol;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingService;
use App\Service\Billing\CostBudgetCalculator;
use App\Service\Billing\PlanLimitEnforcement;
use App\Service\Email\InternalEmailService;
use App\Service\Exception\StreamCancelledException;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Infrastructure\CircuitBreaker;
use App\Service\ModelConfigService;
use App\Service\Notification\DiscordNotificationService;
use App\Service\RateLimitService;
use App\Service\Usage\AiChatUsageMeter;
use App\Service\Usage\CostCalculationService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\TranscriptionUsageRecorder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * A Stop click travels up from the stream callback as a
 * {@see StreamCancelledException}. Wrapping it in a ProviderException made the
 * turn indistinguishable from a provider outage, so the caller rendered an
 * error message on top of the already persisted cancellation.
 */
class AiFacadeStreamCancellationTest extends TestCase
{
    private const MODEL_ID = 464;

    protected function setUp(): void
    {
        LegacyUsageWriter::bind(null);
    }

    public function testChatStreamRethrowsUserCancellationUnwrapped(): void
    {
        $provider = $this->createStub(ChatProviderInterface::class);
        $provider->method('getName')->willReturn('test');
        $provider->method('chatStream')->willThrowException(
            new StreamCancelledException('Stream cancelled by user')
        );

        $facade = $this->facade($provider);

        try {
            $facade->chatStream([['role' => 'user', 'content' => 'hi']], static function (): void {}, 1);
            $this->fail('The cancellation must reach the caller');
        } catch (ProviderException $e) {
            $this->fail('A user cancel must not be reported as a provider failure: '.$e->getMessage());
        } catch (StreamCancelledException $e) {
            $this->assertSame('Stream cancelled by user', $e->getMessage());
        }
    }

    /**
     * #1146: Stop does not undo the provider's bill. The stopped call is
     * written at the model that streamed, from the whole prompt it was sent
     * and everything it streamed until Stop, reasoning included.
     */
    public function testAStoppedStreamIsBilledAtTheModelThatStreamed(): void
    {
        $provider = $this->createStub(ChatProviderInterface::class);
        $provider->method('getName')->willReturn('openrouter');
        $provider->method('chatStream')->willReturnCallback(static function (array $messages, callable $onChunk): array {
            $onChunk(['type' => 'reasoning', 'content' => str_repeat('Weighing the options. ', 20)]);
            $onChunk(['type' => 'content', 'content' => 'Half an answer']);
            $onChunk(['type' => 'content', 'content' => ' that stops here']);

            return ['usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'cached_tokens' => 0, 'cache_creation_tokens' => 0]];
        });

        $stored = [];
        $facade = $this->facade($provider);
        $facade->setUsageMeter($this->usageMeter($stored));

        $chunks = 0;
        try {
            $facade->chatStream([
                ['role' => 'system', 'content' => str_repeat('You answer with care and cite your sources. ', 30)],
                ['role' => 'user', 'content' => 'Plan my week'],
            ], static function () use (&$chunks): void {
                if (++$chunks > 2) {
                    throw new StreamCancelledException('Stream cancelled by user');
                }
            }, 7, ['model' => 'z-ai/glm-5.4']);
            $this->fail('The cancellation must reach the caller');
        } catch (StreamCancelledException) {
        }

        $this->assertSame('AI_CALL', $stored['action'] ?? null, 'the stopped call has a usage row');
        $this->assertSame('openrouter', $stored['provider']);
        $this->assertSame('z-ai/glm-5.4', $stored['model']);
        $this->assertSame(self::MODEL_ID, $stored['model_id']);
        $this->assertGreaterThan(0.0, (float) $stored['cost']);
        $this->assertGreaterThan(250, $stored['prompt_tokens'], 'the whole prompt counts, not the user line alone');
        $this->assertGreaterThan(50, $stored['completion_tokens'], 'streamed reasoning counts as output');
        $this->assertSame('cancelled', json_decode((string) $stored['metadata'], true)['status'] ?? null);
    }

    /**
     * A document is written into the argument of a tool call. Nobody sees that
     * text while it streams, but the provider bills it as output.
     *
     * @param array<string, mixed> $options
     * @param list<mixed>          $chunks
     */
    #[DataProvider('toolCalls')]
    public function testAStopWhileTheModelWritesAToolCallBillsWhatItWrote(array $options, array $chunks): void
    {
        $provider = $this->createStub(ChatProviderInterface::class);
        $provider->method('getName')->willReturn('openrouter');
        $provider->method('chatStream')->willReturnCallback(static function (array $messages, callable $onChunk) use ($chunks): array {
            foreach ($chunks as $chunk) {
                $onChunk($chunk);
            }

            throw new StreamCancelledException('Stream cancelled by user');
        });
        $stored = [];
        $facade = $this->facade($provider);
        $facade->setUsageMeter($this->usageMeter($stored));

        try {
            $facade->chatStream([['role' => 'user', 'content' => 'Write the report']], static function (): void {}, 7, ['model' => 'z-ai/glm-5.4', 'tools' => [['type' => 'function', 'function' => ['name' => 'create_document']]]] + $options);
            $this->fail('The cancellation must reach the caller');
        } catch (StreamCancelledException) {
        }

        $this->assertGreaterThanOrEqual(1_000, $stored['completion_tokens'] ?? 0, '4,000 bytes of the document were written');
    }

    /** @return iterable<string, array{array<string, mixed>, list<mixed>}> */
    public static function toolCalls(): iterable
    {
        yield 'a native tool call' => [[], [
            ['type' => 'tool_call_delta', 'index' => 0, 'id' => 'c1', 'name' => 'create_document', 'arguments' => ''],
            ['type' => 'tool_call_delta', 'index' => 0, 'id' => null, 'name' => null, 'arguments' => str_repeat('text', 1_000)],
        ]];
        yield 'a tool call written as text' => [[TextToolProtocol::OPTION => true], [TextToolProtocol::OPEN, str_repeat('text', 1_000)]];
    }

    /**
     * #4209: Claude names the whole input side with the first event. The row
     * of a stopped stream holds those counts and not an estimate that takes
     * the prompt for written to the cache.
     */
    public function testAStoppedClaudeStreamHoldsTheInputTokensClaudeNamed(): void
    {
        $stored = [];
        $chunks = [];
        $this->stopClaudeAfter(1, $stored, $chunks);

        $this->assertSame(17_418, $stored['prompt_tokens']);
        $this->assertSame(13_973, $stored['cached_tokens']);
        $this->assertSame(3_441, $stored['cache_creation_tokens']);
        $this->assertSame(102, $stored['completion_tokens'], '408 bytes of text, with the chunk the Stop met');
        $this->assertSame(17_520, $stored['tokens']);
        $this->assertSame(1, $stored['estimated']);
        $this->assertSame('cancelled', json_decode((string) $stored['metadata'], true)['status'] ?? null);
        $this->assertSame([['type' => 'content', 'content' => str_repeat('a', 400)]], $chunks, 'the counts never reach the chat as a chunk');
    }

    public function testAClaudeStreamThatEndsKeepsTheUsageItReturnsAndCostsNoLess(): void
    {
        $stored = [];
        $chunks = $chunksUntilStop = [];
        $this->stopClaudeAfter(null, $stored, $chunks);

        $this->assertSame([17_418, 13_973, 3_441, 62, 0], [$stored['prompt_tokens'], $stored['cached_tokens'], $stored['cache_creation_tokens'], $stored['completion_tokens'], $stored['estimated']]);
        $this->assertSame(['content', 'content', 'finish'], array_column($chunks, 'type'));

        $stopped = [];
        $this->stopClaudeAfter(1, $stopped, $chunksUntilStop);
        $moreOutput = ($stopped['completion_tokens'] - $stored['completion_tokens']) * 6.40 / 1_000_000;
        $this->assertEqualsWithDelta((float) $stored['cost'] + $moreOutput, (float) $stopped['cost'], 0.000002, 'a stopped answer costs what a complete one of its length does');
    }

    /**
     * Streams a Claude answer over a warm cache through the real provider.
     *
     * @param int|null             $chunksUntilStop null lets the stream end
     * @param array<string, mixed> $stored          the BUSELOG insert, once written
     * @param list<mixed>          $chunks          what reached the chat
     */
    private function stopClaudeAfter(?int $chunksUntilStop, array &$stored, array &$chunks): void
    {
        $events = [
            ['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 4, 'cache_read_input_tokens' => 13_973, 'cache_creation_input_tokens' => 3_441, 'output_tokens' => 1]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => str_repeat('a', 400)]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'the rest']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 62]],
            ['type' => 'message_stop'],
        ];
        $body = array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events);
        $facade = $this->facade(new AnthropicProvider(new MockHttpClient(new MockResponse($body)), new NullLogger(), 'test-key'));
        $facade->setUsageMeter($this->usageMeter($stored));

        try {
            $facade->chatStream([['role' => 'user', 'content' => 'Plan my week']], static function (mixed $chunk) use (&$chunks, $chunksUntilStop): void {
                if (null !== $chunksUntilStop && \count($chunks) >= $chunksUntilStop) {
                    throw new StreamCancelledException('Stream cancelled by user');
                }
                $chunks[] = $chunk;
            }, 7, ['model' => 'claude-opus-5-6', 'model_id' => self::MODEL_ID]);
            $this->assertNull($chunksUntilStop, 'The cancellation must reach the caller');
        } catch (StreamCancelledException) {
            $this->assertNotNull($chunksUntilStop);
        }
    }

    private function facade(ChatProviderInterface $provider): AiFacade
    {
        $registry = $this->createStub(ProviderRegistry::class);
        $registry->method('getChatProvider')->willReturn($provider);

        $circuitBreaker = $this->createStub(CircuitBreaker::class);
        $circuitBreaker->method('execute')->willReturnCallback(static fn (callable $callback) => $callback());

        // recordFailure() returns an enum, which PHPUnit cannot invent a
        // default for, so the stub has to name one explicitly.
        $health = $this->createStub(ModelHealthRecorder::class);
        $health->method('recordFailure')->willReturn(FailureKind::Cancelled);

        return new AiFacade(
            $registry,
            $this->createStub(ModelConfigService::class),
            $circuitBreaker,
            new NullLogger(),
            $this->createStub(UserUploadPathBuilder::class),
            $this->createStub(DiscordNotificationService::class),
            $this->createStub(InternalEmailService::class),
            $this->createStub(CacheInterface::class),
            $this->createStub(CacheItemPoolInterface::class),
            $this->createStub(HiggsfieldCredentialResolver::class),
            $this->createStub(TranscriptionUsageRecorder::class),
            $health,
            '/tmp'
        );
    }

    /**
     * The real meter, usage writer and price calculation; only the catalog
     * row and the database are stand-ins. The row is the most expensive
     * zero-retention host's price, as the OpenRouter catalog stores it.
     *
     * @param array<string, mixed> $stored the BUSELOG insert, once written
     */
    private function usageMeter(array &$stored): AiChatUsageMeter
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn('OpenRouter');
        $model->method('getPriceIn')->willReturn(1.85);
        $model->method('getPriceOut')->willReturn(6.40);
        $model->method('getInUnit')->willReturn('per1M');
        $model->method('getOutUnit')->willReturn('per1M');
        $model->method('getJson')->willReturn([]);
        $models = $this->createStub(ModelRepository::class);
        $models->method('findChatIdByProvider')->willReturnMap([['openrouter', 'z-ai/glm-5.4', self::MODEL_ID]]);
        $models->method('find')->willReturnCallback(static fn (mixed $id): ?Model => self::MODEL_ID === $id ? $model : null);

        $connection = $this->createStub(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params = []) use (&$stored): int {
            if (str_contains($sql, 'INSERT INTO BUSELOG')) {
                $stored = $params;
            }

            return 1;
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $config = $this->createStub(ConfigRepository::class);
        $config->method('getValue')->willReturn('2.5');

        $limits = new RateLimitService(
            $config,
            $em,
            new NullLogger(),
            new PlanLimitEnforcement($this->createStub(BillingService::class), $this->createStub(ConfigRepository::class)),
            new CostCalculationService($models, $this->createStub(ModelPriceHistoryRepository::class), new NullLogger()),
            $this->createStub(CostBudgetCalculator::class),
        );

        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($user);

        return new AiChatUsageMeter($limits, $users, $models, new NullLogger());
    }
}
