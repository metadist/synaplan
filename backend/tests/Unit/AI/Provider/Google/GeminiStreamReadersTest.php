<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Google;

use App\AI\Messages\Translator\GeminiMessagesTranslator;
use App\AI\Provider\Google\GoogleChat;
use App\AI\StructuredOutput\StructuredOutputCapability;
use App\AI\StructuredOutput\StructuredOutputTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Both readers of a Gemini stream count it the same (#4147, item 7): the
 * chat provider and the `/v1/messages` gateway.
 *
 * Each one reads the streams recorded on 2027-01-02, cut after every chunk.
 * Google names its own sum with each chunk (`totalTokenCount`), so that is
 * what either reader has to arrive at, wherever the stream ends. The gateway
 * used to add the thinking of each chunk to the output of the chunk before:
 * on the gemini-3.5-flash stream it held 6,895 output tokens after five
 * chunks of thinking, where Google had counted 2,532.
 */
final class GeminiStreamReadersTest extends TestCase
{
    use GoogleApiDouble;
    use RecordedGeminiStreams;

    #[DataProvider('recordedStreamsCutAfterEachChunk')]
    public function testTheChatProviderCountsWhatGoogleCounted(string $name, int $chunks): void
    {
        $counted = $this->chatUsage($name, $chunks);
        $google = self::recorded($name)['chunks'][$chunks - 1]['usageMetadata'];

        self::assertSame($google['promptTokenCount'], $counted['prompt_tokens']);
        self::assertSame($google['totalTokenCount'] - $google['promptTokenCount'], $counted['completion_tokens']);
        self::assertSame($google['totalTokenCount'], $counted['total_tokens']);
    }

    #[DataProvider('recordedStreamsCutAfterEachChunk')]
    public function testTheGatewayCountsWhatGoogleCounted(string $name, int $chunks): void
    {
        $counted = $this->gatewayUsage($name, $chunks);
        $google = self::recorded($name)['chunks'][$chunks - 1]['usageMetadata'];

        self::assertSame($google['promptTokenCount'], $counted['input_tokens']);
        self::assertSame($google['totalTokenCount'] - $google['promptTokenCount'], $counted['output_tokens']);
    }

    #[DataProvider('recordedStreamsCutAfterEachChunk')]
    public function testBothReadersAgree(string $name, int $chunks): void
    {
        $chat = $this->chatUsage($name, $chunks);
        $gateway = $this->gatewayUsage($name, $chunks);

        self::assertSame(
            [$chat['prompt_tokens'], $chat['completion_tokens'], $chat['cached_tokens']],
            [$gateway['input_tokens'] + $gateway['cache_read_input_tokens'], $gateway['output_tokens'], $gateway['cache_read_input_tokens']],
        );
    }

    /**
     * @return array<string, int>
     */
    private function chatUsage(string $name, int $chunks): array
    {
        $chat = new GoogleChat(
            $this->api([new MockResponse([self::sse($name, $chunks)])]),
            new NullLogger(),
            new StructuredOutputTranslator(new StructuredOutputCapability()),
        );

        return $chat->chatStream([['role' => 'user', 'content' => 'Hi']], static function (mixed $event): void {
        }, ['model' => self::recorded($name)['model']])['usage'];
    }

    /**
     * @return array<string, int> the usage the gateway returns for metering, in Anthropic's names
     */
    private function gatewayUsage(string $name, int $chunks): array
    {
        $closing = [];
        $returned = (new GeminiMessagesTranslator(new MockHttpClient(new MockResponse(self::sse($name, $chunks)))))->stream(
            ['model' => self::recorded($name)['model'], 'max_tokens' => 32, 'messages' => [['role' => 'user', 'content' => 'hi']]],
            ['api_key' => 'k', 'upstream_url' => 'https://generativelanguage.googleapis.com'],
            static function (array $event) use (&$closing): void {
                if ('message_delta' === $event['event']) {
                    $closing = $event['data']['usage'];
                }
            },
        );

        $usage = $returned->toAnthropicUsage();
        self::assertSame($usage, $closing, 'The closing event names what the call returns for metering.');

        return $usage;
    }
}
