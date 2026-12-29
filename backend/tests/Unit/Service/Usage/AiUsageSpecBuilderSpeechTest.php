<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Usage;

use App\AI\Interface\ReportsSpeechUsageInterface;
use App\AI\Pipeline\AiCall;
use App\AI\Pipeline\AiCallContext;
use App\AI\Pipeline\AiCallOptions;
use App\AI\Pipeline\AiCallOutcome;
use App\AI\Pipeline\AiCallPayload;
use App\AI\Pipeline\AiCallResult;
use App\AI\Pipeline\AiCallSource;
use App\AI\Pipeline\AiCallTimings;
use App\AI\Pipeline\AiCapability;
use App\AI\Pipeline\AiUsage;
use App\AI\Service\SpeechCallUsage;
use App\AI\Service\SpeechStreamUsage;
use App\Model\SpeechTokenUsage;
use App\Repository\ModelRepository;
use App\Service\RateLimitService;
use App\Service\Usage\AiUsageSpecBuilder;
use App\Service\Usage\CostCalculationService;
use PHPUnit\Framework\TestCase;

/**
 * The usage row the pipeline hook writes for a text-to-speech call (#4034).
 *
 * With the hook on, it is the only row of the call; in shadow mode it is
 * compared with the row of the caller's own writer. Both take the usage from
 * the same answer, so both carry what the provider reported.
 */
final class AiUsageSpecBuilderSpeechTest extends TestCase
{
    private const TEXT = 'Guten Morgen zusammen.';

    public function testTheTokensAProviderReportedAreInTheUsageOfTheCall(): void
    {
        $usage = SpeechCallUsage::of($this->provider(new SpeechTokenUsage(6, 45, 1.8)), self::TEXT);

        $spec = $this->builder()->build($this->call(), $this->answered($usage));

        self::assertSame(['AUDIOS', [
            'provider' => 'google',
            'model' => 'gemini-3.8-flash-tts',
            'model_id' => 451,
            'media_usage' => ['characters' => 22, 'speech_tokens' => ['text_in' => 6, 'audio_out' => 45], 'audio_seconds' => 1.8],
        ]], $spec);
    }

    /**
     * Speech that is streamed is billed like stored speech, under its own
     * action: it is read aloud a sentence at a time, and every sentence would
     * use up one of the few audios a plan allows (#4138).
     */
    public function testAStreamedCallIsAReadAloudRowWithTheSameUsage(): void
    {
        $usage = SpeechCallUsage::of($this->provider(new SpeechTokenUsage(6, 45, 1.8)), self::TEXT);
        $stored = $this->builder()->build($this->call(), $this->answered($usage));

        $streamed = $this->builder()->build($this->call(AiCapability::SynthesizeStream), $this->answered($usage));

        self::assertNotNull($stored);
        self::assertSame(['READ_ALOUD', $stored[1]], $streamed);
    }

    /**
     * The row the caller writes for a stream when the hook does not, and the
     * row the hook writes: the same metadata, so shadow mode finds no
     * difference and the three modes store the same row.
     */
    public function testTheCallersRowOfAStreamIsTheRowOfTheHook(): void
    {
        $kept = new SpeechStreamUsage('google', 'gemini-3.8-flash-tts', 451, mb_strlen(self::TEXT));
        $usage = $kept->keep(SpeechCallUsage::of($this->provider(new SpeechTokenUsage(6, 45, 1.8)), self::TEXT));

        $spec = $this->builder()->build($this->call(AiCapability::SynthesizeStream), $this->answered($usage));

        self::assertNotNull($spec);
        self::assertSame($spec[1], $kept->rowMetadata());
    }

    public function testTheHookAndTheCallersWriterRecordTheSameUsage(): void
    {
        $usage = SpeechCallUsage::of($this->provider(new SpeechTokenUsage(6, 45, 1.8)), self::TEXT);
        // What AiFacade::synthesize() hands the caller, and what a writer makes of it.
        $answer = ['text_length' => mb_strlen(self::TEXT)] + SpeechCallUsage::resultField($usage);
        $written = ['characters' => $answer['text_length']] + SpeechTokenUsage::reportedIn($answer);

        $spec = $this->builder()->build($this->call(), $this->answered($usage));

        self::assertNotNull($spec);
        self::assertSame($written, $spec[1]['media_usage']);
    }

    public function testAnAnswerWithoutTokensCarriesTheLengthOfItsAudio(): void
    {
        $usage = SpeechCallUsage::of($this->provider(new SpeechTokenUsage(audioSeconds: 1.8)), self::TEXT);

        $spec = $this->builder()->build($this->call(), $this->answered($usage));

        self::assertNotNull($spec);
        self::assertSame(['characters' => 22, 'audio_seconds' => 1.8], $spec[1]['media_usage']);
    }

    public function testAProviderThatReportsNothingIsRecordedByItsCharacters(): void
    {
        $silent = SpeechCallUsage::of($this->provider(null), self::TEXT);
        // A provider that does not report speech usage at all.
        $plain = SpeechCallUsage::of(null, self::TEXT);

        foreach ([$silent, $plain] as $usage) {
            $spec = $this->builder()->build($this->call(), $this->answered($usage));

            self::assertNotNull($spec);
            self::assertSame(['characters' => 22], $spec[1]['media_usage']);
            self::assertSame([], SpeechCallUsage::resultField($usage));
        }
    }

    private function provider(?SpeechTokenUsage $reported): ReportsSpeechUsageInterface
    {
        $provider = $this->createStub(ReportsSpeechUsageInterface::class);
        $provider->method('takeSpeechUsage')->willReturn($reported);

        return $provider;
    }

    private function builder(): AiUsageSpecBuilder
    {
        return new AiUsageSpecBuilder(
            $this->createStub(CostCalculationService::class),
            $this->createStub(RateLimitService::class),
            $this->createStub(ModelRepository::class),
        );
    }

    private function call(AiCapability $capability = AiCapability::Synthesize): AiCall
    {
        return new AiCall(
            capability: $capability,
            provider: 'google',
            model: 'gemini-3.8-flash-tts',
            context: new AiCallContext(userId: 7, source: AiCallSource::Media),
            payload: AiCallPayload::speechText(self::TEXT),
            options: AiCallOptions::fromArray(['model_id' => 451]),
        );
    }

    private function answered(AiUsage $usage): AiCallResult
    {
        return new AiCallResult(AiCallOutcome::Ok, 'tts_x.wav', $usage, new AiCallTimings());
    }
}
