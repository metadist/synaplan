<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider;

use App\AI\Exception\ChatFailureClassifier;
use App\AI\Exception\ChatFailureReason;
use App\AI\Exception\ProviderException;
use App\AI\Health\FailureClassifier;
use App\AI\Health\FailureKind;
use App\AI\Provider\OpenRouterProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Every provider on AbstractChatCompletionsCloudProvider fails through the
 * same catch. It keeps the upstream HTTP status, so a refused key counts
 * against the key and not against the model the call happened to use.
 */
final class ChatCompletionsUpstreamStatusTest extends TestCase
{
    /** OpenRouter's answer to a revoked or unknown key: no wording a pattern knows. */
    private const REFUSED_KEY = '{"error":{"message":"User not found.","code":401}}';

    /**
     * @return iterable<string, array{string}>
     */
    public static function calls(): iterable
    {
        yield 'chat' => ['chat'];
        yield 'stream' => ['stream'];
        yield 'vision' => ['vision'];
    }

    #[DataProvider('calls')]
    public function testARefusedKeyCountsAgainstTheKeyNotTheModel(string $call): void
    {
        $error = self::failure($call, new MockResponse(self::REFUSED_KEY, ['http_code' => 401, 'response_headers' => ['content-type' => 'application/json']]));

        self::assertSame(401, $error->getUpstreamStatus());
        self::assertSame(FailureKind::Credential, (new FailureClassifier())->classify($error));
        self::assertSame(ChatFailureReason::AuthFailed, (new ChatFailureClassifier())->classify($error));
        self::assertStringStartsWith('OpenRouter ', $error->getMessage());
        self::assertStringEndsWith('User not found.', $error->getMessage());
    }

    /**
     * The chat error card read these from the SDK exception before, and shows
     * the same now. Model health follows the status: a 400 is the request's
     * fault, and OpenRouter's "no endpoints" 404 stays transient, not retired.
     *
     * @return iterable<string, array{string, MockResponse, ChatFailureReason, FailureKind}>
     */
    public static function otherFailures(): iterable
    {
        foreach (['chat', 'stream'] as $call) {
            yield $call.' outage' => [$call, new MockResponse('{"error":{"message":"Provider returned error","code":503}}', ['http_code' => 503, 'response_headers' => ['content-type' => 'application/json']]), ChatFailureReason::UpstreamUnavailable, FailureKind::Transient];
            yield $call.' rate limit' => [$call, new MockResponse('{"error":{"message":"Rate limit exceeded: free-models-per-day","code":429}}', ['http_code' => 429, 'response_headers' => ['content-type' => 'application/json']]), ChatFailureReason::RateLimited, FailureKind::Transient];
            yield $call.' network' => [$call, new MockResponse('', ['error' => 'Connection refused']), ChatFailureReason::UpstreamUnavailable, FailureKind::Transient];
            yield $call.' bad request' => [$call, new MockResponse('{"error":{"message":"Invalid request body","code":400}}', ['http_code' => 400, 'response_headers' => ['content-type' => 'application/json']]), ChatFailureReason::Unknown, FailureKind::UserError];
            yield $call.' no host under the price cap' => [$call, new MockResponse('{"error":{"message":"No endpoints found that satisfy the max price for this request","code":404}}', ['http_code' => 404, 'response_headers' => ['content-type' => 'application/json']]), ChatFailureReason::ModelUnavailable, FailureKind::Transient];
        }
    }

    #[DataProvider('otherFailures')]
    public function testOtherFailuresKeepTheirChatCard(string $call, MockResponse $response, ChatFailureReason $card, FailureKind $kind): void
    {
        $error = self::failure($call, $response);

        self::assertSame($card, (new ChatFailureClassifier())->classify($error));
        self::assertSame($kind, (new FailureClassifier())->classify($error));
    }

    private static function failure(string $call, MockResponse $response): ProviderException
    {
        $provider = new OpenRouterProvider(new NullLogger(), 'sk-or-test-key', httpClient: new MockHttpClient($response));
        $messages = [['role' => 'user', 'content' => 'Hi']];
        $options = ['model' => 'z-ai/glm-5.4'];

        try {
            match ($call) {
                'chat' => $provider->chat($messages, $options),
                'stream' => $provider->chatStream($messages, static function (): void {
                }, $options),
                'vision' => $provider->explainImageMetered('data:image/png;base64,iVBORw0KGgo=', 'What is this?', $options),
                default => throw new \LogicException('unknown call '.$call),
            };
        } catch (ProviderException $e) {
            return $e;
        }

        self::fail('the call should have failed');
    }
}
