<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Provider\Hetzner;

use App\AI\Exception\ChatFailureClassifier;
use App\AI\Exception\ChatFailureReason;
use App\AI\Exception\ProviderException;
use App\AI\Provider\Hetzner\HetznerFailure;
use GuzzleHttp\Psr7\Response;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The bodies are the ones Hetzner sent on 2026-12-16. The test pins what the
 * user is told and how the classifier reads it.
 */
final class HetznerFailureTest extends TestCase
{
    private const MODEL = 'zai-org/GLM-5.3';

    public function testTheSpendingCapIsNotARateLimit(): void
    {
        $error = HetznerFailure::translate($this->wrapped(new Response(429, ['Content-Type' => 'text/plain'], 'ResourceExhausted - token limit exceeded')), self::MODEL);

        self::assertSame(HetznerFailure::CODE_SPENDING_CAP, $error->getContext()['error_code'] ?? null);
        self::assertSame(429, $error->getUpstreamStatus());
        self::assertStringContainsString('spending cap', $error->getMessage());
        self::assertStringContainsString('Hetzner Console', $error->getMessage());
        self::assertSame(ChatFailureReason::QuotaExceeded, $this->classify($error));
    }

    public function testARateLimitCarriesItsWait(): void
    {
        $error = HetznerFailure::translate($this->wrapped(new Response(429, ['Retry-After' => '7'], '{"error":{"message":"rate limit exceeded"}}')), self::MODEL);

        self::assertSame(HetznerFailure::CODE_RATE_LIMIT, $error->getContext()['error_code'] ?? null);
        self::assertSame(7, $error->getContext()['retry_after'] ?? null);
        self::assertSame(ChatFailureReason::RateLimited, $this->classify($error));
    }

    public function testARateLimitWithoutAWaitLeavesItOut(): void
    {
        $error = HetznerFailure::translate($this->wrapped(new Response(429, [], 'slow down')), self::MODEL);

        self::assertArrayNotHasKey('retry_after', $error->getContext());
    }

    public function testInferenceErrorUnauthorizedIsAnUnknownModel(): void
    {
        $error = HetznerFailure::translate($this->wrapped(new Response(401, ['Content-Type' => 'text/plain'], 'inference error: Unauthorized - unauthorized')), 'zai-org/GLM-9');

        self::assertSame(HetznerFailure::CODE_UNKNOWN_MODEL, $error->getContext()['error_code'] ?? null);
        self::assertSame('zai-org/GLM-9', $error->getContext()['requested_model'] ?? null);
        self::assertSame(404, $error->getUpstreamStatus());
        self::assertStringContainsString('"zai-org/GLM-9"', $error->getMessage());
        self::assertSame(ChatFailureReason::ModelUnavailable, $this->classify($error));
    }

    public function testAPlainUnauthorizedIsABadToken(): void
    {
        $error = HetznerFailure::translate($this->wrapped(new Response(401, [], 'unauthorized')), self::MODEL);

        self::assertSame(HetznerFailure::CODE_BAD_TOKEN, $error->getContext()['error_code'] ?? null);
        self::assertStringContainsString('HETZNER_API_KEY', $error->getMessage());
        self::assertSame(ChatFailureReason::AuthFailed, $this->classify($error));
    }

    public function testTheTokenNeverReachesTheMessage(): void
    {
        $error = HetznerFailure::translate($this->wrapped(new Response(401, [], 'unauthorized: hit_fake_not_a_real_token')), self::MODEL);

        self::assertStringNotContainsString('hit_', $error->getMessage());
        self::assertStringNotContainsString('hit_', (string) json_encode($error->getContext()));
    }

    public function testAnotherStatusKeepsTheMessageAndGainsTheStatus(): void
    {
        $original = $this->wrapped(new Response(400, ['Content-Type' => 'application/json'], '{"error":{"message":"max_tokens cannot be greater than max_model_len"}}'));
        $error = HetznerFailure::translate($original, self::MODEL);

        self::assertSame($original->getMessage(), $error->getMessage());
        self::assertSame(400, $error->getUpstreamStatus());
    }

    public function testAnErrorWithoutAResponseIsLeftAlone(): void
    {
        $original = new ProviderException('connection reset', 'hetzner');

        self::assertSame($original, HetznerFailure::translate($original, self::MODEL));
    }

    public function testASilentStreamWithABadTokenSaysSo(): void
    {
        $http = new MockHttpClient(new MockResponse('unauthorized', ['http_code' => 401]));

        $error = HetznerFailure::silentStream($http, 'https://inference.hetzner.com/v1/models', 'fake-key', self::MODEL);

        self::assertSame(HetznerFailure::CODE_BAD_TOKEN, $error->getContext()['error_code'] ?? null);
    }

    public function testASilentStreamForAnUnlistedModelNamesIt(): void
    {
        $http = new MockHttpClient(new MockResponse((string) json_encode(['data' => [['id' => 'zai-org/GLM-5.3'], ['id' => 'BAAI/bge-m3']]])));

        $error = HetznerFailure::silentStream($http, 'https://inference.hetzner.com/v1/models', 'fake-key', 'zai-org/GLM-9');

        self::assertSame(HetznerFailure::CODE_UNKNOWN_MODEL, $error->getContext()['error_code'] ?? null);
        self::assertSame(ChatFailureReason::ModelUnavailable, $this->classify($error));
    }

    public function testASilentStreamForAListedModelIsAnEmptyAnswer(): void
    {
        $http = new MockHttpClient(new MockResponse((string) json_encode(['data' => [['id' => 'zai-org/GLM-5.3']]])));

        $error = HetznerFailure::silentStream($http, 'https://inference.hetzner.com/v1/models', 'fake-key', 'ZAI-ORG/glm-5.3');

        self::assertSame(502, $error->getUpstreamStatus());
        self::assertArrayNotHasKey('error_code', $error->getContext());
    }

    public function testASilentStreamWithoutAClientDoesNotCallOut(): void
    {
        self::assertSame(502, HetznerFailure::silentStream(null, 'https://inference.hetzner.com/v1/models', 'fake-key', self::MODEL)->getUpstreamStatus());
        self::assertSame(502, HetznerFailure::silentStream(new MockHttpClient(), 'https://inference.hetzner.com/v1/models', '', self::MODEL)->getUpstreamStatus());
    }

    public function testASilentStreamSurvivesANetworkError(): void
    {
        $http = new MockHttpClient(new MockResponse('', ['error' => 'connection refused']));

        self::assertSame(502, HetznerFailure::silentStream($http, 'https://inference.hetzner.com/v1/models', 'fake-key', self::MODEL)->getUpstreamStatus());
    }

    public function testAForbiddenTokenIsABadToken(): void
    {
        $error = HetznerFailure::translate($this->wrapped(new Response(403, [], 'forbidden')), self::MODEL);

        self::assertSame(HetznerFailure::CODE_BAD_TOKEN, $error->getContext()['error_code'] ?? null);
        self::assertSame(ChatFailureReason::AuthFailed, $this->classify($error));
    }

    public function testAPrivateResponseOfAnotherExceptionIsNotRead(): void
    {
        $other = new class(new Response(429, [], 'token limit exceeded')) extends \RuntimeException {
            public function __construct(private readonly ResponseInterface $response)
            {
                parent::__construct('other client error: '.$this->response->getStatusCode());
            }
        };
        $error = new ProviderException('Hetzner API error', 'hetzner', null, 0, $other);

        self::assertSame($error, HetznerFailure::translate($error, self::MODEL));
    }

    /**
     * The openai-php exceptions keep the PSR response in a public
     * `$response`; the chat wrapper puts them behind a ProviderException.
     */
    private function wrapped(ResponseInterface $response): ProviderException
    {
        $sdk = 429 === $response->getStatusCode()
            ? new RateLimitException($response)
            : new ErrorException('upstream error', $response);

        return new ProviderException('Hetzner API error: upstream error', 'hetzner', null, 0, $sdk);
    }

    private function classify(ProviderException $error): ChatFailureReason
    {
        return (new ChatFailureClassifier())->classify($error);
    }
}
