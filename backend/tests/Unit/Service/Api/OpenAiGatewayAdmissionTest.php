<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Security\FreeApiGatewayGuard;
use App\Service\Api\OpenAiChatCompletionRequest;
use App\Service\Api\OpenAiGatewayAdmission;
use App\Service\Api\OpenAiGatewayException;
use App\Service\RateLimitService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class OpenAiGatewayAdmissionTest extends TestCase
{
    private function limits(bool $rateAllowed, bool $budgetAllowed, bool $expectRateCheck = true): RateLimitService
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($expectRateCheck ? self::once() : self::never())
            ->method('checkLimit')
            ->with(self::isInstanceOf(User::class), 'MESSAGES')
            ->willReturn(['allowed' => $rateAllowed]);
        $limits->method('checkCostBudget')->willReturn(['allowed' => $budgetAllowed]);

        return $limits;
    }

    private function gatedDemoRequest(): Request
    {
        $request = Request::create('/v1/chat/completions', 'POST');
        $request->attributes->set('api_key', (new ApiKey())
            ->setOwnerId(7)
            ->setKey('sk_test')
            ->setStatus('active')
            ->setName('demo')
            ->setScopes(['freeapi']));
        $request->attributes->set(FreeApiGatewayGuard::GATED_ATTRIBUTE, true);

        return $request;
    }

    private function refusal(RateLimitService $limits, Request $request): ?OpenAiGatewayException
    {
        try {
            OpenAiGatewayAdmission::admit($limits, $request, new User(), 'MESSAGES');
        } catch (OpenAiGatewayException $e) {
            return $e;
        }

        return null;
    }

    public function testARequestWithinLimitAndBudgetIsAdmitted(): void
    {
        self::assertNull($this->refusal($this->limits(true, true), Request::create('/v1/chat/completions', 'POST')));
    }

    public function testTheRateLimitRefusesWith429(): void
    {
        $refusal = $this->refusal($this->limits(false, true), Request::create('/v1/chat/completions', 'POST'));

        self::assertNotNull($refusal);
        self::assertSame(429, $refusal->httpStatus);
        self::assertSame('rate_limit_exceeded', $refusal->errorCode);
    }

    public function testAnExhaustedBudgetRefusesWithInsufficientQuota(): void
    {
        $refusal = $this->refusal($this->limits(true, false), Request::create('/v1/chat/completions', 'POST'));

        self::assertNotNull($refusal);
        self::assertSame(429, $refusal->httpStatus);
        self::assertSame('insufficient_quota', $refusal->errorCode);
    }

    public function testTheDemoGateSkipsTheRateLimitButNeverTheBudget(): void
    {
        self::assertNull($this->refusal($this->limits(false, true, false), $this->gatedDemoRequest()));

        $refusal = $this->refusal($this->limits(false, false, false), $this->gatedDemoRequest());
        self::assertNotNull($refusal);
        self::assertSame('insufficient_quota', $refusal->errorCode);
    }

    public function testTheGatedAttributeAloneDoesNotSkipTheRateLimitForOtherKeys(): void
    {
        $request = Request::create('/v1/chat/completions', 'POST');
        $request->attributes->set(FreeApiGatewayGuard::GATED_ATTRIBUTE, true);

        self::assertNotNull($this->refusal($this->limits(false, true), $request));
    }

    public function testTheRateLimitResponseSaysWhenToRetry(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn(['allowed' => false, 'used' => 10, 'limit' => 10, 'reset_at' => time() + 120]);
        $limits->method('checkCostBudget')->willReturn(['allowed' => true]);

        $refusal = $this->refusal($limits, Request::create('/v1/chat/completions', 'POST'));
        self::assertNotNull($refusal);
        $response = $refusal->toResponse();

        self::assertSame(429, $response->getStatusCode());
        self::assertGreaterThanOrEqual(119, (int) $response->headers->get('Retry-After'));
        self::assertSame('10', $response->headers->get('x-ratelimit-limit-requests'));
        self::assertSame('0', $response->headers->get('x-ratelimit-remaining-requests'));
    }

    public function testTheRefusalRendersTheOpenAiErrorShape(): void
    {
        $body = json_decode((string) OpenAiGatewayException::budgetExhausted()->toResponse()->getContent(), true);

        self::assertSame(['message', 'type', 'param', 'code'], array_keys($body['error']));
        self::assertSame('insufficient_quota', $body['error']['type']);
        self::assertNull($body['error']['param']);
    }

    /**
     * @param list<string>         $scopes
     * @param array<string, mixed> $fields
     */
    #[DataProvider('coverage')]
    public function testAKeyForTheModelsAsksForNothingElse(array $scopes, array $fields, ?string $refusal): void
    {
        $request = new Request(attributes: ['api_key' => (new ApiKey())->setScopes($scopes)]);
        $body = ['messages' => [['role' => 'user', 'content' => 'Fix the test']], ...$fields];
        try {
            OpenAiGatewayAdmission::assertCovered($request, OpenAiChatCompletionRequest::fromJson((string) json_encode($body)));
            $code = null;
        } catch (OpenAiGatewayException $e) {
            self::assertSame(403, $e->httpStatus);
            $code = $e->errorCode;
        }

        self::assertSame($refusal, $code);
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, ?string}> */
    public static function coverage(): iterable
    {
        $ownTools = [['type' => 'function', 'function' => ['name' => 'read_file']]];
        yield 'a model with the tools of the client' => [['models'], ['model' => 'z-ai/glm-5.3', 'tools' => $ownTools], null];
        yield 'the default model' => [['models'], [], null];
        yield 'an empty list of Synaplan tools' => [['models'], ['synaplan_tools' => []], null];
        yield 'connected services' => [['models'], ['synaplan_tools' => ['mcp']], 'insufficient_scope'];
        yield 'the web search' => [['models'], ['synaplan_tools' => ['web_search']], 'insufficient_scope'];
        yield 'an assistant' => [['models'], ['model' => 'assistant:contract-review'], 'insufficient_scope'];
        yield 'connected services with API access' => [['api'], ['synaplan_tools' => ['mcp']], null];
        yield 'an assistant with API access' => [['api'], ['model' => 'assistant:contract-review'], null];
    }
}
