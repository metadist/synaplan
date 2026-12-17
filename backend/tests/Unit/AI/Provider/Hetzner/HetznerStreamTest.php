<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Hetzner;

use App\AI\Exception\ProviderException;
use App\AI\Provider\Hetzner\HetznerFailure;
use App\AI\Provider\HetznerProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Hetzner refuses a stream with a plain-text 401 and no content type. The
 * SDK reads only `data:` lines, so without the guard the user would see an
 * empty answer instead of the reason.
 */
final class HetznerStreamTest extends TestCase
{
    private const MODELS = '{"object":"list","data":[{"id":"zai-org/GLM-5.3"},{"id":"zai-org/GLM-5.3-Flash"}]}';

    public function testARefusedStreamWithABadTokenSaysSo(): void
    {
        $http = new MockHttpClient([
            new MockResponse('unauthorized', ['http_code' => 401]),
            new MockResponse('unauthorized', ['http_code' => 401]),
        ]);

        $error = $this->failureOf($this->provider($http), 'zai-org/GLM-5.3');

        self::assertSame(HetznerFailure::CODE_BAD_TOKEN, $error->getContext()['error_code'] ?? null);
        self::assertSame(2, $http->getRequestsCount(), 'the stream, then one GET /models');
    }

    public function testARefusedStreamForAnUnknownModelNamesIt(): void
    {
        $http = new MockHttpClient([
            new MockResponse('inference error: Unauthorized - unauthorized', ['http_code' => 401, 'response_headers' => ['Content-Type' => 'text/plain']]),
            new MockResponse(self::MODELS, ['response_headers' => ['Content-Type' => 'application/json']]),
        ]);

        $error = $this->failureOf($this->provider($http), 'zai-org/GLM-9');

        self::assertSame(HetznerFailure::CODE_UNKNOWN_MODEL, $error->getContext()['error_code'] ?? null);
        self::assertStringContainsString('"zai-org/GLM-9"', $error->getMessage());
    }

    public function testAStreamThatAnswersIsPassedOnWithItsFinishLast(): void
    {
        $chunks = [
            ['choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'reasoning' => 'thinking'], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => ['content' => 'Hallo'], 'finish_reason' => null]]],
            ['choices' => [['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 3, 'total_tokens' => 12]],
        ];
        $body = '';
        foreach ($chunks as $chunk) {
            $body .= 'data: '.json_encode(['id' => 'c1', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'zai-org/GLM-5.3'] + $chunk)."\n\n";
        }
        $body .= "data: [DONE]\n\n";
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($body, &$requests): MockResponse {
            $requests[] = json_decode($options['body'], true);

            return new MockResponse($body, ['response_headers' => ['Content-Type' => 'text/event-stream']]);
        });

        $events = [];
        $result = $this->provider($http)->chatStream([['role' => 'user', 'content' => 'hi']], static function (mixed $event) use (&$events): void {
            $events[] = $event;
        }, ['model' => 'zai-org/GLM-5.3', 'reasoning' => false]);

        self::assertSame(['type' => 'reasoning', 'content' => 'thinking'], $events[0]);
        self::assertContains('Hallo', $events);
        self::assertSame(9, $result['usage']['prompt_tokens']);
        self::assertSame('low', $requests[0]['reasoning_effort'] ?? null, 'thinking off sends GLM its cheapest level');
        self::assertCount(1, $requests, 'a working stream makes no extra call');
    }

    private function provider(MockHttpClient $http): HetznerProvider
    {
        return new HetznerProvider(new NullLogger(), apiKey: 'fake-key', http: $http);
    }

    public function testImageReadingNamesTheSpendingCap(): void
    {
        $http = new MockHttpClient(new MockResponse('ResourceExhausted - token limit exceeded', ['http_code' => 429, 'response_headers' => ['Content-Type' => 'text/plain']]));

        try {
            $this->provider($http)->explainImageMetered('data:image/png;base64,iVBORw0KGgo=');
            self::fail('expected a provider exception');
        } catch (ProviderException $e) {
            self::assertSame(HetznerFailure::CODE_SPENDING_CAP, $e->getContext()['error_code'] ?? null);
            self::assertSame('zai-org/GLM-5.3-Flash', $e->getContext()['model'] ?? null);
        }
    }

    private function failureOf(HetznerProvider $provider, string $model): ProviderException
    {
        $events = [];
        try {
            $provider->chatStream([['role' => 'user', 'content' => 'hi']], static function (mixed $event) use (&$events): void {
                $events[] = $event;
            }, ['model' => $model]);
        } catch (ProviderException $e) {
            self::assertSame([], array_filter($events, static fn (mixed $event): bool => is_string($event) && '' !== $event), 'no text reached the user');

            return $e;
        }
        self::fail('expected a provider exception');
    }
}
