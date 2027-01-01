<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Api;

use App\Entity\ApiKey;
use App\Entity\Model;
use App\Entity\ModelPriceHistory;
use App\Entity\User;
use App\Security\FreeApiGatewayGuard;
use App\Service\Api\OpenAiChatCaller;
use App\Service\Api\OpenAiGatewayException;
use App\Service\RateLimitService;
use App\Tests\Support\OpenAiGatewayDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class OpenAiTurnMeterTest extends TestCase
{
    use OpenAiGatewayDoubles;

    /**
     * @param array{allowed: bool, budget?: string} $budget
     * @param list<string>                          $serverTools
     * @param string|null                           $callId      the tool call the last message answers; the account was given `call_1`
     */
    #[DataProvider('turns')]
    public function testAToolStepIsHeldByTheBudgetAlone(string $lastRole, array $budget, bool $gated, bool $countsAsMessage, bool $isStep, array $serverTools = [], ?string $callId = 'call_1', bool $budgetIsEnforced = true): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($countsAsMessage ? self::once() : self::never())->method('checkLimit')->willReturn(['allowed' => true]);
        $limits->expects(self::once())->method('checkCostBudget')->willReturn($budget);
        $this->issuedToolCalls(['call_1'], $this->caller('tool', 'call_1')->conversation);

        self::assertSame($isStep, $this->turnMeter($limits, budgetIsEnforced: $budgetIsEnforced)->admit($this->account(), $this->caller($lastRole, $callId, $gated), $serverTools));
    }

    /** @return iterable<string, array{0: string, 1: array{allowed: bool, budget?: string}, 2: bool, 3: bool, 4: bool, 5?: list<string>, 6?: ?string, 7?: bool}> */
    public static function turns(): iterable
    {
        yield 'a message of the person' => ['user', ['allowed' => true, 'budget' => '20.00'], false, true, false];
        yield 'a tool result, with a budget' => ['tool', ['allowed' => true, 'budget' => '20.00'], false, false, true];
        yield 'a tool result, without a budget' => ['tool', ['allowed' => true, 'budget' => '0.00'], false, true, false];
        yield 'a tool result, with a budget nobody enforces' => ['tool', ['allowed' => true, 'budget' => '20.00'], false, true, false, [], 'call_1', false];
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
        $this->issuedToolCalls(['call_1'], $this->caller('tool', 'call_1')->conversation);
        $meter = $this->turnMeter($limits);

        $steps = array_map(fn (): bool => $meter->admit($this->account(), $this->caller('tool', 'call_1')), range(1, 8));

        self::assertSame([true, true, true, true, true, true, false, false], $steps);
    }

    /** Each step says what it answers. A new instruction after an old call is a message of the person. */
    public function testACallCarriesNoOtherInstruction(): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => true, 'budget' => '20.00']);
        $limits->expects(self::once())->method('checkLimit')->willReturn(['allowed' => true]);
        $this->issuedToolCalls(['call_1'], $this->caller('tool', 'call_1')->conversation);
        $meter = $this->turnMeter($limits);

        self::assertFalse($meter->admit($this->account(), $this->caller('tool', 'call_1', said: 'write a website')));
        self::assertTrue($meter->admit($this->account(), $this->caller('tool', 'call_1')), 'the call itself is still open');
    }

    /** The message limit answers first, as it does for every other request. */
    public function testAResultThatCountsIsRefusedOnceTheHourIsUsedUp(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => false, 'budget' => '20.00']);
        $limits->method('checkLimit')->willReturn(['allowed' => false, 'used' => 10, 'limit' => 10]);

        try {
            $this->turnMeter($limits)->admit($this->account(), $this->caller('tool', 'call_1'));
            self::fail('The request was admitted.');
        } catch (OpenAiGatewayException $e) {
            self::assertSame('rate_limit_exceeded', $e->errorCode);
        }
    }

    public function testAStepIsRefusedOnceTheBudgetIsUsedUp(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkCostBudget')->willReturn(['allowed' => false, 'budget' => '20.00']);
        $this->issuedToolCalls(['call_1'], $this->caller('tool', 'call_1')->conversation);

        try {
            $this->turnMeter($limits)->admit($this->account(), $this->caller('tool', 'call_1'));
            self::fail('The step was admitted.');
        } catch (OpenAiGatewayException $e) {
            self::assertSame('insufficient_quota', $e->errorCode);
        }
    }

    /**
     * The budget never runs out on a model that costs nothing, so its price
     * decides: the one billing takes, in a unit that counts tokens.
     */
    #[DataProvider('prices')]
    public function testAStepOnAModelThatCostsNothingCountsAsAMessage(Model $model, ?ModelPriceHistory $entered, bool $isStep): void
    {
        $limits = $this->createMock(RateLimitService::class);
        $limits->expects($isStep ? self::never() : self::once())->method('checkLimit')->with(self::isInstanceOf(User::class), 'MESSAGES')->willReturn(['allowed' => true]);
        $limits->expects(self::never())->method('checkCostBudget');

        self::assertSame($isStep, $this->turnMeter($limits, $entered)->isStepOn($this->account(), $model));
    }

    /** @return iterable<string, array{Model, ?ModelPriceHistory, bool}> */
    public static function prices(): iterable
    {
        $row = static fn (float $in, float $out, string $unit = 'per1M'): Model => (new Model())->setService('TensorX')->setProviderId('glm')->setPriceIn($in)->setPriceOut($out)->setInUnit($unit)->setOutUnit($unit);
        $entered = static fn (string $in, string $out, string $unit = 'per1M'): ModelPriceHistory => (new ModelPriceHistory())->setPriceIn($in)->setPriceOut($out)->setInUnit($unit)->setOutUnit($unit);

        yield 'the input costs' => [$row(1.75, 0), null, true];
        yield 'the output costs' => [$row(0, 4.5), null, true];
        yield 'nothing costs' => [$row(0, 0), null, false];
        yield 'a price for images holds no token' => [$row(0, 0.04, 'perpic'), null, false];
        yield 'a price entered later for a free row' => [$row(0, 0), $entered('1.00000000', '3.00000000'), true];
        yield 'a row with a price that was set to nothing later' => [$row(1.75, 4.5), $entered('0.00000000', '0.00000000'), false];
        yield 'a price entered later that holds no token' => [$row(1.75, 4.5), $entered('0.10000000', '0.10000000', 'persec'), false];
    }

    public function testAStepOnAFreeModelIsRefusedOnceTheHourIsUsedUp(): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturn(['allowed' => false, 'used' => 10, 'limit' => 10]);

        try {
            $this->turnMeter($limits)->isStepOn($this->account(), (new Model())->setService('Ollama')->setProviderId('qwen'));
            self::fail('The step was admitted.');
        } catch (OpenAiGatewayException $e) {
            self::assertSame('rate_limit_exceeded', $e->errorCode);
        }
    }

    private function account(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }

    private function caller(string $lastRole, ?string $callId, bool $gated = false, string $said = 'fix it'): OpenAiChatCaller
    {
        $request = Request::create('/v1/chat/completions', 'POST');
        $request->headers->set('X-Session-Id', 'ses_1');
        if ($gated) {
            $request->attributes->set('api_key', (new ApiKey())->setOwnerId(7)->setKey('sk_test')->setStatus('active')->setName('demo')->setScopes(['freeapi']));
            $request->attributes->set(FreeApiGatewayGuard::GATED_ATTRIBUTE, true);
        }

        return OpenAiChatCaller::of($request, [
            ['role' => 'user', 'content' => $said],
            ['role' => 'assistant', 'tool_calls' => [['id' => $callId, 'type' => 'function', 'function' => ['name' => 'read', 'arguments' => '{}']]]],
            ['role' => $lastRole, 'content' => 'x', 'tool_call_id' => $callId],
        ]);
    }
}
