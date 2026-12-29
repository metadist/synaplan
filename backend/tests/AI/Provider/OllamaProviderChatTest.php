<?php

declare(strict_types=1);

namespace App\Tests\AI\Provider;

use App\AI\Exception\ProviderException;
use App\AI\Provider\OllamaProvider;
use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Service\Egress\EgressDestination;
use App\Service\Egress\EgressRefusedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Unit tests for OllamaProvider structured-output request shaping (Phase 2b).
 *
 * Ollama's `chat()` goes through the ArdaGnsrn SDK (parameters forwarded
 * unfiltered — asserted here via reflection on the private request-body
 * builder), while `chatStream()` builds its JSON body directly and posts it
 * via Symfony's HttpClient — the "SDK vs raw HTTP divergence" the plan calls
 * out, verified with a {@see MockHttpClient} instead.
 */
final class OllamaProviderChatTest extends TestCase
{
    public function testChatRequestBodyMergesStructuredOutputAsFormat(): void
    {
        $body = $this->buildChatRequestBody([], [
            'structured_output' => new StructuredOutputSchema('sort_result', ['type' => 'object']),
        ], 'llama3.2');

        $this->assertSame(['type' => 'object'], $body['format']);
    }

    public function testChatRequestBodyWithoutStructuredOutputOmitsFormat(): void
    {
        $body = $this->buildChatRequestBody([], [], 'llama3.2');

        $this->assertArrayNotHasKey('format', $body);
    }

    public function testChatStreamRequestMergesStructuredOutputAsFormat(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode(['message' => ['content' => ''], 'done' => true]));
        });

        $provider = $this->providerWithModel($client, 'llama3.2');
        $provider->chatStream(
            [['role' => 'user', 'content' => 'hi']],
            static fn (): null => null,
            ['model' => 'llama3.2', 'structured_output' => new StructuredOutputSchema('sort_result', ['type' => 'object'])],
        );

        $this->assertSame(['type' => 'object'], $captured['format']);
    }

    public function testChatStreamRequestWithoutStructuredOutputOmitsFormat(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = json_decode($opts['body'], true);

            return new MockResponse(json_encode(['message' => ['content' => ''], 'done' => true]));
        });

        $provider = $this->providerWithModel($client, 'llama3.2');
        $provider->chatStream([['role' => 'user', 'content' => 'hi']], static fn (): null => null, ['model' => 'llama3.2']);

        $this->assertArrayNotHasKey('format', $captured);
    }

    /**
     * When the outbound filter refuses the model list, the stream's error
     * still carries the refusal, so the circuit breaker can tell it apart
     * from a provider that is down.
     */
    public function testARefusedModelListStaysTheCauseOfTheStreamError(): void
    {
        $refused = new EgressRefusedException(new EgressDestination('http', 'ollama.invalid', 11434));
        $client = new MockHttpClient(static function () use ($refused): never {
            throw $refused;
        });
        $provider = new OllamaProvider(new NullLogger(), 'http://ollama.invalid:11434', $client);

        try {
            $provider->chatStream([['role' => 'user', 'content' => 'hi']], static function (): void {
            }, ['model' => 'llama3']);
            self::fail('The stream must fail when the model list was refused.');
        } catch (ProviderException $e) {
            self::assertSame($refused, $e->getPrevious());
        }
    }

    public function testANamedDeadlineStopsTheChatAtThatTimeout(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['method' => $method, 'url' => $url, 'timeout' => $opts['timeout'] ?? null, 'max_duration' => $opts['max_duration'] ?? null];

            return new MockResponse(json_encode([
                'message' => ['content' => 'kept'],
                'prompt_eval_count' => 2,
                'eval_count' => 3,
            ], JSON_THROW_ON_ERROR));
        });
        $provider = new OllamaProvider(new NullLogger(), 'http://ollama.invalid:11434', $client);

        $result = $provider->chat(
            [['role' => 'user', 'content' => 'hi']],
            ['model' => 'llama3.2', 'timeout' => 225],
        );

        $this->assertSame('POST', $captured['method']);
        $this->assertStringContainsString('/api/chat', $captured['url']);
        $this->assertSame(225.0, $captured['timeout']);
        $this->assertSame(225.0, $captured['max_duration']);
        $this->assertSame('kept', $result['content']);
        $this->assertSame(2, $result['usage']['prompt_tokens']);
        $this->assertSame(3, $result['usage']['completion_tokens']);
    }

    public function testADeadlinePastFiveMinutesStaysAtTheCap(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['timeout' => $opts['timeout'] ?? null, 'max_duration' => $opts['max_duration'] ?? null];

            return new MockResponse(json_encode(['message' => ['content' => 'kept']], JSON_THROW_ON_ERROR));
        });
        $provider = new OllamaProvider(new NullLogger(), 'http://ollama.invalid:11434', $client);

        $provider->chat([['role' => 'user', 'content' => 'hi']], ['model' => 'llama3.2', 'timeout' => 900]);

        $this->assertSame(300.0, $captured['timeout']);
        $this->assertSame(300.0, $captured['max_duration']);
    }

    public function testANamedStreamDeadlineBoundsTheWholeRequest(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['timeout' => $opts['timeout'] ?? null, 'max_duration' => $opts['max_duration'] ?? null];

            return new MockResponse(json_encode(['message' => ['content' => ''], 'done' => true]));
        });

        $this->providerWithModel($client, 'llama3.2')->chatStream(
            [['role' => 'user', 'content' => 'hi']],
            static fn (): null => null,
            ['model' => 'llama3.2', 'timeout' => 225],
        );

        $this->assertSame(225.0, $captured['timeout']);
        $this->assertSame(225.0, $captured['max_duration']);
    }

    public function testAStreamWithoutADeadlineKeepsTheIdleTimeoutOnly(): void
    {
        $captured = [];
        $client = new MockHttpClient(function (string $method, string $url, array $opts) use (&$captured): MockResponse {
            $captured = ['timeout' => $opts['timeout'] ?? null, 'max_duration' => $opts['max_duration'] ?? null];

            return new MockResponse(json_encode(['message' => ['content' => ''], 'done' => true]));
        });

        $this->providerWithModel($client, 'llama3.2')->chatStream(
            [['role' => 'user', 'content' => 'hi']],
            static fn (): null => null,
            ['model' => 'llama3.2'],
        );

        $this->assertSame(300.0, $captured['timeout']);
        $this->assertSame(0, $captured['max_duration']);
    }

    /**
     * `chatStream()` checks the model is actually pulled before streaming
     * (see {@see OllamaProvider::getAvailableModels()}), which otherwise
     * reaches out over the network. Override it the same way
     * {@see OllamaProviderHasModelTest} does so the test stays offline.
     */
    private function providerWithModel(MockHttpClient $httpClient, string $model): OllamaProvider
    {
        return new class(new NullLogger(), 'http://ollama.invalid:11434', $httpClient, $model) extends OllamaProvider {
            public function __construct(
                NullLogger $logger,
                string $baseUrl,
                MockHttpClient $httpClient,
                private readonly string $model,
            ) {
                parent::__construct($logger, $baseUrl, $httpClient);
            }

            public function getAvailableModels(): array
            {
                return [$this->model];
            }
        };
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     *
     * @return array<string, mixed>
     */
    private function buildChatRequestBody(array $messages, array $options, string $model): array
    {
        $provider = new OllamaProvider(new NullLogger(), 'http://ollama.invalid:11434', new MockHttpClient());

        return (new \ReflectionClass($provider))->getMethod('buildChatRequestBody')->invoke($provider, $messages, $options, $model);
    }
}
