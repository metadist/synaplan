<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\SpeechTokenUsage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpeechTokenUsageTest extends TestCase
{
    private const ROW = ['audio_tokens_per_second' => 25];

    /**
     * `usageMetadata` of a real `gemini-3.8-flash-tts` answer of 2026-12-24:
     * 108 characters of running text, 6.67 seconds of audio.
     */
    private const REPORTED = [
        'promptTokenCount' => 23,
        'candidatesTokenCount' => 163,
        'totalTokenCount' => 186,
        'promptTokensDetails' => [['modality' => 'TEXT', 'tokenCount' => 23]],
        'candidatesTokensDetails' => [['modality' => 'AUDIO', 'tokenCount' => 163]],
        'serviceTier' => 'standard',
    ];

    public function testItReadsTheTextAndAudioTokensGoogleReports(): void
    {
        $usage = SpeechTokenUsage::fromGemini(self::REPORTED, 6.67);

        self::assertSame(23, $usage->textIn);
        self::assertSame(163, $usage->audioOut);
        self::assertSame(['speech_tokens' => ['text_in' => 23, 'audio_out' => 163], 'audio_seconds' => 6.67], $usage->toMediaUsage());
    }

    public function testOnlyTheAudioModalityCountsAsAudio(): void
    {
        $usage = SpeechTokenUsage::fromGemini([
            'promptTokenCount' => 30,
            'candidatesTokenCount' => 180,
            'promptTokensDetails' => [['modality' => 'TEXT', 'tokenCount' => 23], ['modality' => 'IMAGE', 'tokenCount' => 7]],
            'candidatesTokensDetails' => [['modality' => 'TEXT', 'tokenCount' => 17], ['modality' => 'audio', 'tokenCount' => 163]],
        ]);

        self::assertSame(23, $usage->textIn);
        self::assertSame(163, $usage->audioOut);
    }

    public function testAnAnswerWithoutTheSplitCountsItsPlainTokens(): void
    {
        $usage = SpeechTokenUsage::fromGemini(['promptTokenCount' => 23, 'candidatesTokenCount' => 163]);

        self::assertSame(23, $usage->textIn);
        self::assertSame(163, $usage->audioOut);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function answersWithoutUsage(): iterable
    {
        yield 'no usage' => [null];
        yield 'an empty usage' => [[]];
        yield 'a usage that is not a list' => ['n/a'];
        yield 'counts that are not numbers' => [['promptTokenCount' => 'many', 'candidatesTokenCount' => null]];
        yield 'negative counts' => [['promptTokenCount' => -5, 'candidatesTokensDetails' => [['modality' => 'AUDIO', 'tokenCount' => -9]]]];
    }

    #[DataProvider('answersWithoutUsage')]
    public function testAnAnswerWithoutUsageKeepsTheLengthOfItsAudio(mixed $usageMetadata): void
    {
        $usage = SpeechTokenUsage::fromGemini($usageMetadata, 6.67);

        self::assertSame(0, $usage->textIn);
        self::assertSame(0, $usage->audioOut);
        self::assertSame(['audio_seconds' => 6.67], $usage->toMediaUsage());
    }

    public function testAProviderThatSaidNothingAddsNothingToTheUsage(): void
    {
        self::assertSame([], (new SpeechTokenUsage())->toMediaUsage());
        self::assertSame([], SpeechTokenUsage::fromGemini(null, -3.0)->toMediaUsage());
    }

    public function testTheReportedTokensAreBilledAsTheyAre(): void
    {
        $usage = SpeechTokenUsage::usageFor(self::ROW, [
            'characters' => 108,
            'speech_tokens' => ['text_in' => 23, 'audio_out' => 163],
            'audio_seconds' => 9.99,
        ]);

        self::assertSame(['prompt_tokens' => 23, 'completion_tokens' => 163, 'total_tokens' => 186], $usage);
    }

    /** 6.67 seconds at 25 tokens a second are 166.75: the part of a token counts. */
    public function testAnAnswerWithoutTokensIsBilledByTheLengthOfItsAudio(): void
    {
        $usage = SpeechTokenUsage::usageFor(self::ROW, ['characters' => 108, 'audio_seconds' => 6.67]);

        self::assertSame(['prompt_tokens' => 27, 'completion_tokens' => 167, 'total_tokens' => 194], $usage);
    }

    public function testTheTextTokensGoogleReportedAreKeptWhenOnlyTheAudioCountIsMissing(): void
    {
        $usage = SpeechTokenUsage::usageFor(self::ROW, ['characters' => 108, 'speech_tokens' => ['text_in' => 23], 'audio_seconds' => 4.0]);

        self::assertSame(['prompt_tokens' => 23, 'completion_tokens' => 100, 'total_tokens' => 123], $usage);
    }

    /** No answer: 150 characters at 15 a second are ten seconds of speech. */
    public function testACallWithoutAnAnswerIsEstimatedFromItsTextAndMarked(): void
    {
        $usage = SpeechTokenUsage::usageFor(self::ROW, ['characters' => 150]);

        self::assertSame(['prompt_tokens' => 38, 'completion_tokens' => 250, 'total_tokens' => 288, 'estimated' => true], $usage);
    }

    public function testASingleCharacterIsNeverFree(): void
    {
        $usage = SpeechTokenUsage::usageFor(self::ROW, ['characters' => 1]);

        self::assertSame(['prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3, 'estimated' => true], $usage);
    }

    public function testTheRowsOwnAudioRateIsUsed(): void
    {
        $usage = SpeechTokenUsage::usageFor(['audio_tokens_per_second' => 32], ['characters' => 0, 'audio_seconds' => 10.0]);

        self::assertSame(['prompt_tokens' => 0, 'completion_tokens' => 320, 'total_tokens' => 320], $usage);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function callsWithoutSpeechTokens(): iterable
    {
        $call = ['characters' => 150, 'audio_seconds' => 10.0, 'speech_tokens' => ['text_in' => 23, 'audio_out' => 163]];

        yield 'a row without an audio rate' => [[], $call];
        yield 'a row billed per character' => [['audio_tokens_per_second' => 25, 'pricing_mode' => 'per_character'], $call];
        yield 'an audio rate of zero' => [['audio_tokens_per_second' => 0], $call];
        yield 'an audio rate that is not a number' => [['audio_tokens_per_second' => 'fast'], $call];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $mediaUsage
     */
    #[DataProvider('callsWithoutSpeechTokens')]
    public function testEveryOtherCallKeepsTheUsageItHas(array $row, array $mediaUsage): void
    {
        self::assertSame([], SpeechTokenUsage::usageFor($row, $mediaUsage));
    }

    /**
     * The chat row of a "read this aloud" turn, and the row the chat stream
     * writes for a job in the background, name the speech model and hold no
     * speech: a usage of zero tokens, and nothing left to estimate one from.
     *
     * @param array<string, mixed> $mediaUsage
     */
    #[DataProvider('rowsWithoutSpeech')]
    public function testARowOfTheSpeechModelWithoutSpeechHasNothingToBill(array $mediaUsage): void
    {
        $usage = SpeechTokenUsage::usageFor(self::ROW, $mediaUsage);

        self::assertSame(['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'without_speech' => true], $usage);
        self::assertSame(
            ['provider' => 'google', 'model_id' => 451, 'source' => 'WEB', 'media_usage' => $mediaUsage],
            SpeechTokenUsage::billable([
                'provider' => 'google',
                'model_id' => 451,
                'source' => 'WEB',
                'media_usage' => $mediaUsage,
                'input_text' => 'Read this aloud, please.',
                'input_bytes' => 24,
                'response_text' => '__AUDIO_GENERATING__',
                'response_bytes' => 2048,
                'tokens' => 12,
            ], $usage),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function rowsWithoutSpeech(): iterable
    {
        yield 'no media usage' => [[]];
        yield 'a call with nothing to count' => [['characters' => 0]];
        yield 'another kind of media' => [['images' => 1]];
        yield 'text tokens without audio' => [['speech_tokens' => ['text_in' => 23]]];
    }

    public function testARowIsEstimatedFromItsTextUnlessItsUsageSaysItHasNoSpeech(): void
    {
        $row = ['model_id' => 320, 'input_text' => 'Read this aloud.', 'response_bytes' => 4096, 'tokens' => 12];

        self::assertSame($row, SpeechTokenUsage::billable($row, []));
        self::assertSame($row, SpeechTokenUsage::billable($row, ['prompt_tokens' => 3, 'completion_tokens' => 7, 'total_tokens' => 10]));
        self::assertSame($row, SpeechTokenUsage::billable($row, SpeechTokenUsage::usageFor(self::ROW, ['characters' => 150])));
    }

    public function testAnExplicitPerTokenModeIsAPerTokenRow(): void
    {
        $usage = SpeechTokenUsage::usageFor(self::ROW + ['pricing_mode' => 'per_token'], ['audio_seconds' => 1.0]);

        self::assertSame(25, $usage['completion_tokens'] ?? null);
    }

    public function testAWriterTakesOnlyTheSpeechEntriesOfASynthesisResult(): void
    {
        $result = [
            'filename' => 'tts_x.wav',
            'text_length' => 108,
            'speech_usage' => ['speech_tokens' => ['text_in' => 23, 'audio_out' => 163], 'audio_seconds' => 6.67, 'characters' => 5],
        ];

        self::assertSame(['speech_tokens' => ['text_in' => 23, 'audio_out' => 163], 'audio_seconds' => 6.67], SpeechTokenUsage::reportedIn($result));
        self::assertSame([], SpeechTokenUsage::reportedIn(['filename' => 'tts_x.mp3', 'text_length' => 108]));
        self::assertSame([], SpeechTokenUsage::reportedIn(['speech_usage' => 'none']));
    }
}
