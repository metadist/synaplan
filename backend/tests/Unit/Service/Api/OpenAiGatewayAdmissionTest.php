<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Entity\ApiKey;
use App\Entity\Model;
use App\Entity\User;
use App\Security\FreeApiGatewayGuard;
use App\Service\Api\OpenAiChatCaller;
use App\Service\Api\OpenAiChatCompletionRequest;
use App\Service\Api\OpenAiGatewayAdmission;
use App\Service\Api\OpenAiGatewayException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\RateLimitService;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class OpenAiGatewayAdmissionTest extends TestCase
{
    use OpenAiGatewayDoubles;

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

    private function account(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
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
     * @param array{allowed: bool, budget?: string} $budget
     * @param list<string>                          $serverTools
     * @param string|null                           $callId      the tool call the last message answers; the account was given `call_1`
     */
    #[DataProvider('turns')]
    public function testAToolStepIsHeldByTheBudgetAlone(string $lastRole, array $budget, bool $gated, bool $countsAsMessage, bool $isStep, array $serverTools = [], ?string $callId = 'call_1'): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($countsAsMessage ? self::once() : self::never())->method('checkLimit')->willReturn(['allowed' => true]);
        $limits->method('checkCostBudget')->willReturn($budget);
        $request = $gated ? $this->gatedDemoRequest() : Request::create('/v1/chat/completions', 'POST');
        $caller = OpenAiChatCaller::of($request, [['role' => 'user', 'content' => 'fix it'], ['role' => $lastRole, 'content' => 'x', 'tool_call_id' => $callId]]);

        self::assertSame($isStep, OpenAiGatewayAdmission::admitTurn($limits, $this->issuedToolCalls(['call_1']), $this->account(), $caller, $serverTools));
    }

    /** @return iterable<string, array{0: string, 1: array{allowed: bool, budget?: string}, 2: bool, 3: bool, 4: bool, 5?: list<string>, 6?: ?string}> */
    public static function turns(): iterable
    {
        yield 'a message of the person' => ['user', ['allowed' => true, 'budget' => '20.00'], false, true, false];
        yield 'a tool result, with a budget' => ['tool', ['allowed' => true, 'budget' => '20.00'], false, false, true];
        yield 'a tool result, without a budget' => ['tool', ['allowed' => true, 'budget' => '0.00'], false, true, false];
        yield 'a tool result with Synaplan tools' => ['tool', ['allowed' => true, 'budget' => '20.00'], false, true, false, ['web_search']];
        yield 'a tool result the caller made up' => ['tool', ['allowed' => true, 'budget' => '20.00'], false, true, false, [], 'call_2'];
        yield 'a tool result that answers no call' => ['tool', ['allowed' => true, 'budget' => '20.00'], false, true, false, [], null];
        yield 'a tool result through the Demo gate' => ['tool', ['allowed' => true, 'budget' => '20.00'], true, false, false];
    }

    /** One tool call cannot carry an hour of messages: after a few attempts the same result counts as one. */
    public function testAResultThatComesBackAgainAndAgainCounts(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => true, 'budget' => '20.00']);
        $limits->expects(self::exactly(2))->method('checkLimit')->willReturn(['allowed' => true]);
        $issued = $this->issuedToolCalls(['call_1']);
        $caller = OpenAiChatCaller::of(new Request(), [['role' => 'tool', 'content' => 'x', 'tool_call_id' => 'call_1']]);

        $steps = array_map(fn (): bool => OpenAiGatewayAdmission::admitTurn($limits, $issued, $this->account(), $caller), range(1, 8));

        self::assertSame([true, true, true, true, true, true, false, false], $steps);
    }

    /** The budget never runs out on a model that costs nothing. */
    public function testAStepOnAFreeModelCountsAsAMessage(): void
    {
        $user = new User();

        self::assertTrue(OpenAiGatewayAdmission::admitStep($this->limits(false, true, false), $user, (new Model())->setPriceIn(1.75)));
        self::assertTrue(OpenAiGatewayAdmission::admitStep($this->limits(false, true, false), $user, (new Model())->setPriceOut(4.5)));
        self::assertFalse(OpenAiGatewayAdmission::admitStep($this->limits(true, true), $user, new Model()));

        $this->expectExceptionObject(OpenAiGatewayException::rateLimited(new RateLimitExceededException('MESSAGES', 10, 10)));
        OpenAiGatewayAdmission::admitStep($this->limits(false, true), $user, new Model());
    }

    public function testAToolStepIsRefusedOnceTheBudgetIsUsedUp(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => false, 'budget' => '20.00']);

        try {
            OpenAiGatewayAdmission::admitTurn($limits, $this->issuedToolCalls(['call_1']), $this->account(), OpenAiChatCaller::of(new Request(), [['role' => 'tool', 'content' => 'x', 'tool_call_id' => 'call_1']]));
            self::fail('The step was admitted.');
        } catch (OpenAiGatewayException $e) {
            self::assertSame('insufficient_quota', $e->errorCode);
        }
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
