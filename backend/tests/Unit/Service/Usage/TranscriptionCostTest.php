<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ModelPriceHistoryRepository;
use App\Repository\ModelRepository;
use App\Service\Usage\CostCalculationService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A transcription reaches the cost calculation as its audio length only
 * (`media_usage.duration_seconds`), and a `per_second` row bills priceIn and
 * priceOut on that length. Gemini 3.5 Transcribe is the one speech-to-text
 * row whose provider charges two parts, the audio and the transcript, so it
 * authors both per minute.
 */
final class TranscriptionCostTest extends TestCase
{
    private const GEMINI_TRANSCRIBE = 'google:gemini-3.5-transcribe:sound2text';

    /**
     * Google: $2.00 / 1M audio tokens at 25 tokens/s is $0.003 a minute, and
     * it publishes the transcript ($12.00 / 1M text tokens) as $0.002 a minute.
     */
    public function testAMinuteOfGeminiTranscribeCostsTheAudioAndTheTranscript(): void
    {
        $costs = $this->serviceFor(ModelCatalog::find(self::GEMINI_TRANSCRIBE)[0]);

        $cost = $costs->calculateMediaUsageCost(360, $costs->getPricingMode(360), ['duration_seconds' => 60.0]);

        self::assertSame(['0.005000', '0.003000', '0.002000'], [$cost->totalCost, $cost->inputCost, $cost->outputCost]);
    }

    /**
     * @param array<string, mixed> $row catalog row
     */
    private function serviceFor(array $row): CostCalculationService
    {
        $model = $this->createStub(Model::class);
        $model->method('getService')->willReturn($row['service']);
        $model->method('getProviderId')->willReturn($row['providerId']);
        $model->method('getPriceIn')->willReturn((float) $row['priceIn']);
        $model->method('getPriceOut')->willReturn((float) $row['priceOut']);
        $model->method('getInUnit')->willReturn($row['inUnit']);
        $model->method('getOutUnit')->willReturn($row['outUnit']);
        $model->method('getJson')->willReturn($row['json']);

        $models = $this->createStub(ModelRepository::class);
        $models->method('find')->willReturn($model);
        $history = $this->createStub(ModelPriceHistoryRepository::class);
        $history->method('findPriceAtTimestamp')->willReturn(null);

        return new CostCalculationService($models, $history, new NullLogger());
    }
}
