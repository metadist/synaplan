<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Media\RenderedImageSize;
use App\Service\Usage\CostCalculationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CostCalculationServiceTest extends TestCase
{
    private ModelRepository&MockObject $modelRepository;
    private ModelPriceHistoryRepository&MockObject $priceHistoryRepository;
    private CostCalculationService $service;

    protected function setUp(): void
    {
        $this->modelRepository = $this->createMock(ModelRepository::class);
        $this->priceHistoryRepository = $this->createMock(ModelPriceHistoryRepository::class);

        $this->service = new CostCalculationService(
            $this->modelRepository,
            $this->priceHistoryRepository,
            new NullLogger(),
        );
    }

    public function testCalculateCostWithNoModelReturnsZero(): void
    {
        $result = $this->service->calculateCost(100, 50, 0, 0, null);

        $this->assertSame('0.000000', $result->totalCost);
        $this->assertSame('0.000000', $result->inputCost);
        $this->assertSame('0.000000', $result->outputCost);
        $this->assertSame(0, $result->billedInputTokens);
    }

    public function testCalculateCostWithMissingModelReturnsZero(): void
    {
        $this->modelRepository->expects(self::any())->method('find')->with(999)->willReturn(null);

        $result = $this->service->calculateCost(100, 50, 0, 0, 999);

        $this->assertSame('0.000000', $result->totalCost);
    }

    public function testCalculateCostWithTokenBasedModel(): void
    {
        $model = $this->createModelMock(1, 'openai', 5.0, 15.0, 'per1M', 'per1M');

        $this->modelRepository->expects(self::any())->method('find')->with(1)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateCost(1000, 500, 0, 0, 1);

        $expectedInputCost = 1000 * (5.0 / 1_000_000);
        $expectedOutputCost = 500 * (15.0 / 1_000_000);
        $expectedTotal = $expectedInputCost + $expectedOutputCost;

        $this->assertSame(number_format($expectedTotal, 6, '.', ''), $result->totalCost);
        $this->assertSame(1000, $result->billedInputTokens);
    }

    public function testCalculateCostAppliesLongContextTierAboveThreshold(): void
    {
        // grok-4.7: base 2/6 per 1M, at-or-above-200k tier 4/12.
        $model = $this->createModelMock(20, 'xAI', 2.0, 6.0, 'per1M', 'per1M', [], 'grok-4.7');

        $this->modelRepository->expects(self::any())->method('find')->with(20)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $promptTokens = 250_000;
        $completionTokens = 1_000;
        $result = $this->service->calculateCost($promptTokens, $completionTokens, 0, 0, 20);

        $expectedInput = $promptTokens * (4.0 / 1_000_000);
        $expectedOutput = $completionTokens * (12.0 / 1_000_000);

        $this->assertSame(number_format($expectedInput, 6, '.', ''), $result->inputCost);
        $this->assertSame(number_format($expectedOutput, 6, '.', ''), $result->outputCost);
        $this->assertSame(number_format($expectedInput + $expectedOutput, 6, '.', ''), $result->totalCost);
    }

    public function testCalculateCostUsesBaseTierBelowThreshold(): void
    {
        $model = $this->createModelMock(21, 'Google', 2.0, 12.0, 'per1M', 'per1M', [], 'gemini-3.1-pro-preview');

        $this->modelRepository->expects(self::any())->method('find')->with(21)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $promptTokens = 100_000;
        $completionTokens = 1_000;
        $result = $this->service->calculateCost($promptTokens, $completionTokens, 0, 0, 21);

        $expectedInput = $promptTokens * (2.0 / 1_000_000);
        $expectedOutput = $completionTokens * (12.0 / 1_000_000);

        $this->assertSame(number_format($expectedInput, 6, '.', ''), $result->inputCost);
        $this->assertSame(number_format($expectedOutput, 6, '.', ''), $result->outputCost);
    }

    public function testCalculateCostWithoutContextTierIsUnaffectedByHugePrompt(): void
    {
        // A model with no context tier must bill the flat base rate even for a
        // huge prompt — no regression for the vast majority of models (#1319).
        $model = $this->createModelMock(22, 'OpenAI', 5.0, 15.0, 'per1M', 'per1M', [], 'gpt-4o');

        $this->modelRepository->expects(self::any())->method('find')->with(22)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $promptTokens = 500_000;
        $result = $this->service->calculateCost($promptTokens, 1_000, 0, 0, 22);

        $expectedInput = $promptTokens * (5.0 / 1_000_000);
        $this->assertSame(number_format($expectedInput, 6, '.', ''), $result->inputCost);
    }

    public function testCalculateMediaCostWithNoModelReturnsZero(): void
    {
        $result = $this->service->calculateMediaCost(null, 1000, 0);

        $this->assertSame('0.000000', $result->totalCost);
    }

    public function testCalculateMediaCostPerCharacter(): void
    {
        $model = $this->createModelMock(
            2,
            'openai',
            0.000015,
            0.0,
            'perChar',
            'perChar',
            ['pricing_mode' => 'per_character'],
        );

        $this->modelRepository->expects(self::any())->method('find')->with(2)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $characters = 500;
        $result = $this->service->calculateMediaCost(2, (float) $characters, 0);

        $expectedCost = $characters * 0.000015;
        $this->assertSame(number_format($expectedCost, 6, '.', ''), $result->totalCost);
        $this->assertSame(number_format($expectedCost, 6, '.', ''), $result->inputCost);
        $this->assertSame('0.000000', $result->outputCost);
        $this->assertSame(0, $result->billedInputTokens);
    }

    public function testCalculateMediaCostPerImage(): void
    {
        $model = $this->createModelMock(
            3,
            'openai',
            0.0,
            0.04,
            'perImage',
            'perImage',
            ['pricing_mode' => 'per_image'],
        );

        $this->modelRepository->expects(self::any())->method('find')->with(3)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(3, 0, 2.0);

        $expectedCost = 2 * 0.04;
        $this->assertSame(number_format($expectedCost, 6, '.', ''), $result->totalCost);
        $this->assertSame('0.000000', $result->inputCost);
        $this->assertSame(number_format($expectedCost, 6, '.', ''), $result->outputCost);
    }

    public function testCalculateMediaCostPerSecond(): void
    {
        $model = $this->createModelMock(
            4,
            'openai',
            0.0001,
            0.0,
            'perSec',
            'perSec',
            ['pricing_mode' => 'per_second'],
        );

        $this->modelRepository->expects(self::any())->method('find')->with(4)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $durationSeconds = 30.0;
        $result = $this->service->calculateMediaCost(4, $durationSeconds, 0);

        $expectedCost = 30.0 * 0.0001;
        $this->assertSame(number_format($expectedCost, 6, '.', ''), $result->totalCost);
    }

    public function testCalculateMediaCostPerHourTranscription(): void
    {
        // Groq whisper-large-v3: authored $0.111/hour, billed on audio seconds
        // (#1314). RateLimitService passes duration to both in/out quantities.
        $model = $this->createModelMock(7, 'Groq', 0.111, 0.0, 'perhour', '-', ['pricing_mode' => 'per_second']);

        $this->modelRepository->expects(self::any())->method('find')->with(7)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        // A full hour of audio must cost exactly the hourly rate.
        $result = $this->service->calculateMediaCost(7, 3600.0, 3600.0);

        $this->assertSame('0.111000', $result->totalCost);
    }

    public function testCalculateMediaCostPerMinuteTranscription(): void
    {
        // OpenAI whisper-1: authored $0.006/min, billed on audio seconds (#1314).
        $model = $this->createModelMock(8, 'OpenAI', 0.006, 0.0, 'permin', '-', ['pricing_mode' => 'per_second']);

        $this->modelRepository->expects(self::any())->method('find')->with(8)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        // 120 seconds = 2 minutes → 2 × $0.006.
        $result = $this->service->calculateMediaCost(8, 120.0, 120.0);

        $this->assertSame(number_format(2 * 0.006, 6, '.', ''), $result->totalCost);
    }

    /**
     * @return array<string, mixed>
     */
    private function gptImageJson(): array
    {
        return [
            'pricing_mode' => 'per_image',
            'default_quality' => 'medium',
            'default_size' => '1024x1024',
            'quality_prices' => [
                'low' => ['1024x1024' => 0.011, '1024x1536' => 0.016, '1536x1024' => 0.016],
                'medium' => ['1024x1024' => 0.042, '1024x1536' => 0.063, '1536x1024' => 0.063],
                'high' => ['1024x1024' => 0.167, '1024x1536' => 0.25, '1536x1024' => 0.25],
            ],
        ];
    }

    public function testCalculateMediaCostImageHighQualityTier(): void
    {
        // #1315: high-quality 1024² must bill $0.167, not the flat $0.042.
        $model = $this->createModelMock(10, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(10)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(10, 0, 1.0, null, null, 'high', '1024x1024');

        $this->assertSame('0.167000', $result->totalCost);
    }

    public function testFlareCapabilityPricesUseMediumForGenerationAndHighForEdits(): void
    {
        $flare = ModelCatalog::find('openai:gpt-image-2.5-flare:text2pic')[0];
        $model = $this->createModelMock(348, 'OpenAI', 0.0, (float) $flare['priceOut'], 'perImage', 'perImage', $flare['json'], 'gpt-image-2.5-flare', 'text2pic');

        $this->modelRepository->expects(self::never())->method('find');
        $this->priceHistoryRepository->expects(self::never())->method('findPriceAtTimestamp');

        $prices = $this->service->imageCapabilityPrices($model);

        self::assertNotNull($prices);
        self::assertEqualsWithDelta(0.01317, $prices['TEXT2PIC'], 0.000001);
        self::assertEqualsWithDelta(0.05268, $prices['PIC2PIC'], 0.000001);
    }

    public function testAChatRowHasNoCapabilityPrices(): void
    {
        $model = $this->createModelMock(1, 'OpenAI', 0.15, 0.6, 'per1M', 'per1M', [], 'gpt', 'chat');
        $this->modelRepository->expects(self::never())->method('find');
        $this->priceHistoryRepository->expects(self::never())->method('findPriceAtTimestamp');

        self::assertNull($this->service->imageCapabilityPrices($model));
    }

    public function testAFlareEditRenderedLandscapeCostsTheLandscapeHighPrice(): void
    {
        // #2404: the 4:3 edit comes back at 1448x1086, which is billed as the
        // landscape tier, not as the high 1024² price that used to be recorded.
        $flare = ModelCatalog::find('openai:gpt-image-2.5-flare:text2pic')[0];
        $model = $this->createModelMock(348, 'OpenAI', 0.0, (float) $flare['priceOut'], 'perImage', 'perImage', $flare['json']);
        $this->modelRepository->expects(self::any())->method('find')->with(348)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $size = RenderedImageSize::billingKey('1448x1086');
        $result = $this->service->calculateMediaCost(348, 0, 1.0, null, null, 'high', $size);

        $this->assertSame('1536x1024', $size);
        $this->assertSame('0.041160', $result->totalCost);
    }

    public function testCalculateMediaCostImageLowQualityPortraitTier(): void
    {
        // #1315: low-quality portrait must bill $0.016 (4x cheaper than flat).
        $model = $this->createModelMock(11, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(11)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(11, 0, 1.0, null, null, 'low', '1024x1536');

        $this->assertSame('0.016000', $result->totalCost);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unpricedSizes(): iterable
    {
        yield 'smaller than the priced portrait' => ['880x1184', '0.063000'];
        yield 'smaller than the priced square' => ['512x512', '0.042000'];
        yield 'four times the square' => ['2048x2048', '0.168000'];
        yield 'a letter page' => ['2528x3264', '0.330504'];
        yield 'twice the landscape' => ['3072x1024', '0.126000'];
        yield 'not a size' => ['auto', '0.042000'];
    }

    /**
     * A size without a price of its own costs the priced size of its shape,
     * times its pixel count: more pixels are never billed as fewer.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unpricedSizes')]
    public function testAnUnpricedImageSizeIsBilledByItsShapeAndPixelCount(string $size, string $expected): void
    {
        $model = $this->createModelMock(15, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(15)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(15, 0, 1.0, null, null, 'medium', $size);

        $this->assertSame($expected, $result->totalCost);
    }

    public function testAShapeTheTableDoesNotPriceIsBilledFromTheDefaultSizeByItsPixelCount(): void
    {
        $json = $this->gptImageJson();
        $json['quality_prices'] = ['medium' => ['1024x1024' => 0.042]];
        $model = $this->createModelMock(16, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $json);
        $this->modelRepository->expects(self::any())->method('find')->with(16)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $this->assertSame('0.252000', $this->service->calculateMediaCost(16, 0, 1.0, null, null, 'medium', '2048x3072')->totalCost);
        $this->assertSame('0.042000', $this->service->calculateMediaCost(16, 0, 1.0, null, null, 'medium', '880x1184')->totalCost);
    }

    public function testCalculateMediaCostImageStandardAliasMapsToMedium(): void
    {
        // The app's legacy 'standard' quality must map to the medium tier,
        // mirroring OpenAIProvider's quality map.
        $model = $this->createModelMock(12, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(12)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(12, 0, 1.0, null, null, 'standard', '1024x1024');

        $this->assertSame('0.042000', $result->totalCost);
    }

    public function testCalculateMediaCostImageFallsBackToDefaultTierWhenUnspecified(): void
    {
        // No quality/size passed → default_quality (medium) + default_size (1024²).
        $model = $this->createModelMock(13, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(13)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(13, 0, 1.0);

        $this->assertSame('0.042000', $result->totalCost);
    }

    public function testCalculateMediaCostImageAutoQualityUsesDefault(): void
    {
        // 'auto' lets OpenAI pick the tier (we can't know which) → bill the
        // model's default_quality (medium), so we never bill $0.
        $model = $this->createModelMock(14, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(14)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(14, 0, 2.0, null, null, 'auto', '1024x1024');

        // 2 images × medium 1024² ($0.042).
        $this->assertSame('0.084000', $result->totalCost);
    }

    public function testCalculateMediaCostImageXhighAndMaxTiers(): void
    {
        // GPT Image 2.5 adds xhigh / max. Billing must pass those through
        // rather than collapsing them to 'high' (which would under-bill).
        $json = $this->gptImageJson();
        $json['quality_prices']['xhigh'] = ['1024x1024' => 0.09366];
        $json['quality_prices']['max'] = ['1024x1024' => 0.21072];
        $model = $this->createModelMock(17, 'OpenAI', 0.0, 0.01317, 'perImage', 'perImage', $json);
        $this->modelRepository->expects(self::any())->method('find')->with(17)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $xhigh = $this->service->calculateMediaCost(17, 0, 1.0, null, null, 'xhigh', '1024x1024');
        $this->assertSame('0.093660', $xhigh->totalCost);

        $max = $this->service->calculateMediaCost(17, 0, 1.0, null, null, 'max', '1024x1024');
        $this->assertSame('0.210720', $max->totalCost);
    }

    public function testCalculateMediaCostImageXhighOnLegacyTiersBillsHigh(): void
    {
        // gpt-image-1 has no xhigh row. The provider clamps xhigh → high
        // before calling OpenAI; billing must follow (not fall back to medium).
        $model = $this->createModelMock(18, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(18)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(18, 0, 1.0, null, null, 'xhigh', '1024x1024');

        $this->assertSame('0.167000', $result->totalCost);
    }

    public function testCalculateMediaCostImageUnknownQualityBillsHigh(): void
    {
        // OpenAIProvider defaults unknown quality values to 'high' before
        // sending, so billing must follow suit — falling back to medium would
        // under-bill the high-tier image actually generated (~4x).
        $model = $this->createModelMock(16, 'OpenAI', 0.0, 0.042, 'perImage', 'perImage', $this->gptImageJson());
        $this->modelRepository->expects(self::any())->method('find')->with(16)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(16, 0, 1.0, null, null, 'ultra-mega', '1024x1024');

        $this->assertSame('0.167000', $result->totalCost);
    }

    public function testCalculateMediaCostImageWithoutTierTableUsesFlatPrice(): void
    {
        // A per_image model without quality_prices keeps the flat priceOut even
        // when quality/size are supplied (no regression for DALL·E/TheHive).
        $model = $this->createModelMock(15, 'OpenAI', 0.0, 0.04, 'perImage', 'perImage', ['pricing_mode' => 'per_image']);
        $this->modelRepository->expects(self::any())->method('find')->with(15)->willReturn($model);
        $this->priceHistoryRepository->method('findPriceAtTimestamp')->willReturn(null);

        $result = $this->service->calculateMediaCost(15, 0, 1.0, null, null, 'high', '1024x1024');

        $this->assertSame('0.040000', $result->totalCost);
    }

    public function testCalculateMediaCostReturnsZeroForTokenBasedModel(): void
    {
        $model = $this->createModelMock(
            5,
            'openai',
            5.0,
            15.0,
            'per1M',
            'per1M',
            ['pricing_mode' => 'per_token'],
        );

        $this->modelRepository->expects(self::any())->method('find')->with(5)->willReturn($model);

        $result = $this->service->calculateMediaCost(5, 1000, 0);

        $this->assertSame('0.000000', $result->totalCost);
    }

    public function testGetPricingModeReturnsDefaultForMissingModel(): void
    {
        $this->modelRepository->method('find')->willReturn(null);

        $this->assertSame('per_token', $this->service->getPricingMode(999));
    }

    public function testGetPricingModeReturnsDefaultForNull(): void
    {
        $this->assertSame('per_token', $this->service->getPricingMode(null));
    }

    public function testGetPricingModeReturnsModelMode(): void
    {
        $model = $this->createModelMock(
            6,
            'openai',
            0.000015,
            0.0,
            'perChar',
            'perChar',
            ['pricing_mode' => 'per_character'],
        );

        $this->modelRepository->expects(self::any())->method('find')->with(6)->willReturn($model);

        $this->assertSame('per_character', $this->service->getPricingMode(6));
    }

    /**
     * @param array<string, mixed> $json
     */
    private function createModelMock(
        int $id,
        string $service,
        float $priceIn,
        float $priceOut,
        string $inUnit = 'per1M',
        string $outUnit = 'per1M',
        array $json = [],
        string $providerId = '',
        string $tag = '',
    ): Model {
        $model = $this->createStub(Model::class);
        $model->method('getId')->willReturn($id);
        $model->method('getService')->willReturn($service);
        $model->method('getPriceIn')->willReturn($priceIn);
        $model->method('getPriceOut')->willReturn($priceOut);
        $model->method('getInUnit')->willReturn($inUnit);
        $model->method('getOutUnit')->willReturn($outUnit);
        $model->method('getJson')->willReturn($json);
        $model->method('getProviderId')->willReturn($providerId);
        $model->method('getTag')->willReturn($tag);

        return $model;
    }
}
