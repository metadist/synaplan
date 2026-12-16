<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\AI\Exception\ProviderException;
use App\Service\Api\GatewayErrorMapper;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\RateLimitExceededException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GatewayErrorMapperTest extends TestCase
{
    public function testAProviderRefusingItsKeyIsA502NeverA401(): void
    {
        $error = GatewayErrorMapper::fromThrowable(
            new ProviderException('Incorrect API key provided: sk-proj-****abcd. You can find your API key at …', 'openai', null, 401),
            'req-42',
        );

        self::assertSame(502, $error->status);
        self::assertSame('upstream_authentication_error', $error->code);
        self::assertSame('api_error', $error->anthropicType());
        self::assertStringNotContainsString('sk-proj', $error->message);
        self::assertStringContainsString('Your Synaplan API key is valid', $error->message);
        self::assertStringEndsWith('Request id: req-42.', $error->message);
    }

    /** A spending cap is a 429 as well, but no retry helps: the client is told so. */
    public function testAProviderQuotaThatIsUsedUpIsInsufficientQuotaNotARateLimit(): void
    {
        $cap = new ProviderException('The monthly spending cap of the Hetzner Inference token is reached.', 'Hetzner', ['error_code' => 'quota_exceeded', 'status_code' => 429], 429);

        $error = GatewayErrorMapper::fromThrowable(new \RuntimeException('chat failed', 0, $cap));

        self::assertSame(429, $error->status);
        self::assertSame('insufficient_quota', $error->code);
        self::assertSame(GatewayErrorMapper::UPSTREAM_QUOTA_MESSAGE, $error->message);
        self::assertStringNotContainsString('Hetzner Inference token', $error->message);

        $limit = new ProviderException('Too many requests', 'Hetzner', ['error_code' => 'rate_limit_exceeded', 'status_code' => 429], 429);
        self::assertSame('rate_limit_exceeded', GatewayErrorMapper::fromThrowable($limit)->code, 'a short rate limit stays one');
    }

    public function testAProvider403IsTreatedLikeA401(): void
    {
        $error = GatewayErrorMapper::fromUpstreamStatus(403, 'project does not have access');

        self::assertSame(502, $error->status);
        self::assertSame('upstream_authentication_error', $error->code);
    }

    public function testAnInternalFailureShowsNoDetail(): void
    {
        $error = GatewayErrorMapper::fromThrowable(
            new \RuntimeException('An exception occurred while executing a query: SQLSTATE[42S02]: Base table BUSER not found in /var/www/backend/src/Repository/UserRepository.php'),
            'req-7',
        );

        self::assertSame(500, $error->status);
        self::assertSame('internal_error', $error->code);
        self::assertSame('Internal error. Request id: req-7.', $error->message);
    }

    public function testAProviderErrorWithoutStatusIsA502(): void
    {
        $error = GatewayErrorMapper::fromThrowable(new ProviderException('No API key configured. Set OPENAI_API_KEY in backend/.env', 'openai'));

        self::assertSame(502, $error->status);
        self::assertStringNotContainsString('OPENAI_API_KEY', $error->message);
    }

    public function testAProviderOutageNamesOnlyTheStatusClass(): void
    {
        $error = GatewayErrorMapper::fromUpstreamStatus(503, 'upstream connect error on 10.0.3.7:443');

        self::assertSame(502, $error->status);
        self::assertSame('The model provider returned an error (HTTP 5xx).', $error->message);
    }

    public function testARefusedRequestKeepsTheProviderReasonWithoutSecrets(): void
    {
        $error = GatewayErrorMapper::fromUpstreamStatus(400, 'Could not process image. key: sk-ant-api03-abcdefghijklmnop, auth: Bearer eyJhbGciOi.payload.sig');

        self::assertSame(400, $error->status);
        self::assertSame('upstream_error', $error->code);
        self::assertStringContainsString('Could not process image', $error->message);
        self::assertStringNotContainsString('sk-ant', $error->message);
        self::assertStringNotContainsString('eyJhbGciOi', $error->message);
    }

    public function testALongReasonIsCapped(): void
    {
        $error = GatewayErrorMapper::fromUpstreamStatus(422, str_repeat('too long input ', 100));

        self::assertLessThan(400, mb_strlen($error->message));
        self::assertStringEndsWith('…', $error->message);
    }

    public function testAToolRefusalSaysToolsAreUnsupported(): void
    {
        $error = GatewayErrorMapper::fromUpstreamStatus(400, 'tool_choice is not supported by this model');

        self::assertSame(400, $error->status);
        self::assertSame('tools_not_supported', $error->code);
    }

    public function testARefusedKeyWinsOverTheToolsHeuristic(): void
    {
        $error = GatewayErrorMapper::fromUpstreamStatus(403, 'Your organization must be verified to use tools with this model');

        self::assertSame(502, $error->status);
        self::assertSame('upstream_authentication_error', $error->code);
    }

    public function testAProviderRateLimitIsA429(): void
    {
        $error = GatewayErrorMapper::fromUpstreamStatus(429);

        self::assertSame(429, $error->status);
        self::assertSame('rate_limit_exceeded', $error->code);
        self::assertSame('rate_limit_error', $error->anthropicType());
    }

    /**
     * @return iterable<string, array{\Throwable, int, string}>
     */
    public static function knownRefusals(): iterable
    {
        yield 'budget' => [new BudgetExhaustedException(), 429, 'insufficient_quota'];
        yield 'rate limit' => [new RateLimitExceededException('MESSAGES', 5, 5, null, time() + 30), 429, 'rate_limit_exceeded'];
        yield 'gateway refusal' => [OpenAiGatewayException::modelNotFound('nope', 'chat'), 404, 'model_not_found'];
    }

    #[DataProvider('knownRefusals')]
    public function testKnownRefusalsKeepTheirMeaning(\Throwable $e, int $status, string $code): void
    {
        $error = GatewayErrorMapper::fromThrowable($e, 'req-1');

        self::assertSame($status, $error->status);
        self::assertSame($code, $error->code);
        self::assertStringNotContainsString('req-1', $error->message);
    }

    public function testARateLimitKeepsItsRetryHeaders(): void
    {
        $error = GatewayErrorMapper::fromThrowable(new RateLimitExceededException('MESSAGES', 5, 5, null, time() + 30));

        self::assertArrayHasKey('Retry-After', $error->headers);
    }

    public function testTheOpenAiBodyHasTheStandardKeys(): void
    {
        $body = GatewayErrorMapper::fromUpstreamStatus(429)->openAiBody();

        self::assertSame(['message', 'type', 'param', 'code'], array_keys($body['error']));
    }
}
