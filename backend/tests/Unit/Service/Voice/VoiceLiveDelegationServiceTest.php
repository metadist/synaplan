<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\DTO\CostResult;
use App\Entity\Model;
use App\Entity\User;
use App\Entity\VoiceSession;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Repository\UserRepository;
use App\Service\Message\MessageProcessor;
use App\Service\ModelConfigService;
use App\Service\RateLimitService;
use App\Service\Usage\AiUsageSpecBuilder;
use App\Service\Usage\CostCalculationService;
use App\Service\Voice\VoiceLiveDelegationService;
use App\Service\Voice\VoiceLiveQuestion;
use App\Service\Voice\VoiceLiveUsageService;
use App\Service\Voice\VoiceTranscriptWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What a delegated answer adds to the live-voice row. The results are shaped
 * as `MessageProcessor::process()` returns them: the usage is in the metadata.
 */
final class VoiceLiveDelegationServiceTest extends TestCase
{
    private const MODEL_ID = 433;

    /**
     * @param array<string, mixed>                          $usage
     * @param array{0: int, 1: int, 2: int, 3: int, 4: int} $expected prompt, completion, cached, cache writes, one-hour cache writes
     */
    #[DataProvider('reportedUsages')]
    public function testEveryTokenCountOfTheAnswerReachesTheCostService(array $usage, array $expected): void
    {
        [$prompt, $completion, $cached, $written, $written1h] = $expected;
        $costs = $this->createMock(CostCalculationService::class);
        $costs->expects($this->once())->method('calculateCost')
            ->with($prompt, $completion, $cached, $written, self::MODEL_ID, null, $written1h)
            ->willReturn(new CostResult('0.010000', '0.004000', '0.006000', '0.000000', [], $prompt));

        $this->answer(['model_id' => self::MODEL_ID, 'usage' => $usage], $costs, ['0.010000', $prompt, $completion]);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array{0: int, 1: int, 2: int, 3: int, 4: int}}>
     */
    public static function reportedUsages(): iterable
    {
        yield 'cached input' => [
            ['prompt_tokens' => 10000, 'completion_tokens' => 100, 'cached_tokens' => 9000],
            [10000, 100, 9000, 0, 0],
        ];
        yield 'cache writes of both lifetimes' => [
            ['prompt_tokens' => 10000, 'completion_tokens' => 100, 'cache_creation_tokens' => 2000, 'cache_creation_1h_tokens' => 500],
            [10000, 100, 0, 2000, 500],
        ];
        yield 'no cache counts' => [['prompt_tokens' => 10, 'completion_tokens' => 4], [10, 4, 0, 0, 0]];
        yield 'the provider reported nothing' => [[], [0, 0, 0, 0, 0]];
    }

    public function testCachedInputIsPricedAtTheCachedRate(): void
    {
        // 1000 x 4.00 + 9000 x 0.20 input, 100 x 20.00 output, per 1M.
        $cost = $this->realCosts()->calculateCost(10000, 100, 9000, 0, self::MODEL_ID);
        self::assertSame('0.005800', $cost->inputCost);

        $this->answer([
            'model_id' => self::MODEL_ID,
            'usage' => ['prompt_tokens' => 10000, 'completion_tokens' => 100, 'cached_tokens' => 9000],
        ], $this->realCosts(), ['0.007800', 10000, 100]);
    }

    /**
     * @param array<string, mixed> $usage
     */
    #[DataProvider('typedChatUsages')]
    public function testASpokenAnswerCostsWhatTheTypedChatPays(array $usage): void
    {
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('getMarkupPercent')->willReturn(10.0);
        $metadata = ['provider' => 'google', 'model' => 'gemini-4-carbon', 'model_id' => self::MODEL_ID, 'usage' => $usage];
        $typed = (new AiUsageSpecBuilder($this->realCosts(), $limits, $this->createStub(ModelRepository::class)))->preview($metadata);
        self::assertGreaterThan(0.0, (float) $typed->rawCost);

        $this->answer($metadata, $this->realCosts(), [$typed->rawCost, $typed->promptTokens, $typed->completionTokens]);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function typedChatUsages(): iterable
    {
        $counts = ['prompt_tokens' => 10000, 'completion_tokens' => 100, 'total_tokens' => 10100];

        yield 'plain' => [$counts];
        yield 'cached input' => [$counts + ['cached_tokens' => 9000]];
        yield 'cache writes' => [$counts + ['cache_creation_tokens' => 2000, 'cache_creation_1h_tokens' => 500]];
        yield 'an amount the provider reported' => [$counts + ['provider_cost' => 0.0123]];
    }

    /**
     * A document, a file analysis or a planned step has its own usage row.
     */
    public function testAnAnswerTheFacadeAlreadyBilledIsShownButNotBilledAgain(): void
    {
        $costs = $this->createMock(CostCalculationService::class);
        $costs->expects($this->never())->method('calculateCost');

        $this->answer([
            'model_id' => self::MODEL_ID,
            'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 60],
            'facade_metered' => true,
            'facade_charged_cost' => '0.021000',
            'facade_price_known' => true,
        ], $costs, ['0.000000', 0, 0], static fn (array $pending): bool => '0.021000' === $pending['cost']
            && true === $pending['price_known']
            && ['prompt_tokens' => 500, 'completion_tokens' => 60, 'total_tokens' => 560] === $pending['usage']);
    }

    public function testAPlanShowsTheTokensOfAllItsStepsAndBillsOnlyTheOpenOnes(): void
    {
        $this->answer([
            'model_id' => self::MODEL_ID,
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10, 'total_tokens' => 110],
            'display_usage' => ['prompt_tokens' => 700, 'completion_tokens' => 90, 'total_tokens' => 790],
        ], $this->realCosts(), ['0.000600', 100, 10], static fn (array $pending): bool => 700 === $pending['usage']['prompt_tokens']
            && 90 === $pending['usage']['completion_tokens']);
    }

    /**
     * @param array<string, mixed>                        $metadata the metadata of the handler result
     * @param array{0: string, 1: int, 2: int}            $billed   cost, prompt and completion tokens the voice row gets
     * @param (\Closure(array<string, mixed>): bool)|null $shown    checks the reply the chat keeps; null for an incognito call
     */
    private function answer(array $metadata, CostCalculationService $costs, array $billed, ?\Closure $shown = null): void
    {
        $voice = $this->createMock(VoiceLiveUsageService::class);
        $voice->method('isIncognito')->willReturn(null === $shown);
        $voice->method('chargedAmount')->willReturnArgument(1);
        $voice->expects($this->once())->method('addAnswer')->with($this->isInstanceOf(VoiceSession::class), ...$billed);
        $voice->expects(null === $shown ? $this->never() : $this->once())->method('savePendingReply')
            ->with($this->isInstanceOf(VoiceSession::class), $this->callback($shown ?? static fn (): bool => false));

        $processor = $this->createStub(MessageProcessor::class);
        $processor->method('process')->willReturn([
            'success' => true,
            'response' => ['content' => 'It is four.', 'metadata' => $metadata],
        ]);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn((new User())->setMail('voice@synaplan.internal'));
        $transcripts = $this->createStub(VoiceTranscriptWriter::class);
        $transcripts->method('record')->willReturn(null);

        $service = new VoiceLiveDelegationService(
            $processor,
            $voice,
            $transcripts,
            $costs,
            $this->createStub(ModelConfigService::class),
            $users,
            new NullLogger(),
        );
        $answer = $service->answer(
            (new VoiceSession())->setUserId(4)->setStatus('live'),
            VoiceLiveQuestion::spoken('What time is it?'),
        );

        self::assertSame('It is four.', $answer['text']);
    }

    private function realCosts(): CostCalculationService
    {
        $model = (new Model())
            ->setService('Google')
            ->setProviderId('gemini-4-carbon')
            ->setPriceIn(4.0)
            ->setInUnit('per1M')
            ->setPriceOut(20.0)
            ->setOutUnit('per1M')
            ->setJson(['cache_read_price_per_1M' => 0.20]);
        (new \ReflectionProperty(Model::class, 'id'))->setValue($model, self::MODEL_ID);
        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);

        return new CostCalculationService($models, $history, new NullLogger());
    }
}
