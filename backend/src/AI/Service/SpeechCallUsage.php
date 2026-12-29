<?php

declare(strict_types=1);

namespace App\AI\Service;

use App\AI\Interface\ReportsSpeechUsageInterface;
use App\AI\Pipeline\AiUsage;
use App\Model\SpeechTokenUsage;

/**
 * The usage of one text-to-speech call, as the pipeline and the caller of
 * {@see AiFacade::synthesize()} get it.
 *
 * Every call counts the characters of its text. A provider that bills the
 * speech by token ({@see ReportsSpeechUsageInterface}) adds what it reported:
 * text input as prompt tokens, audio output as completion tokens, and the
 * length of the audio.
 */
final class SpeechCallUsage
{
    private function __construct()
    {
    }

    /**
     * Asked once the provider call has returned: the provider hands its
     * usage out a single time. `$reporter` is the provider of the call when
     * it reports speech usage, and null for every other provider.
     */
    public static function of(?ReportsSpeechUsageInterface $reporter, string $text): AiUsage
    {
        $reported = $reporter?->takeSpeechUsage() ?? new SpeechTokenUsage();

        return new AiUsage(
            promptTokens: $reported->textIn,
            completionTokens: $reported->audioOut,
            totalTokens: $reported->textIn + $reported->audioOut,
            durationSeconds: $reported->audioSeconds,
            characterCount: mb_strlen($text),
        );
    }

    /**
     * What the provider reported, as the entries of `media_usage` a usage
     * writer adds next to `characters`. Empty when it reported nothing.
     *
     * @return array<string, mixed>
     */
    public static function mediaUsage(?AiUsage $usage): array
    {
        return null !== $usage
            ? (new SpeechTokenUsage($usage->promptTokens, $usage->completionTokens, $usage->durationSeconds))->toMediaUsage()
            : [];
    }

    /**
     * The field a synthesis result carries for the writer of its usage row.
     *
     * @return array{speech_usage?: array<string, mixed>}
     */
    public static function resultField(?AiUsage $usage): array
    {
        $reported = self::mediaUsage($usage);

        return [] !== $reported ? [SpeechTokenUsage::RESULT_KEY => $reported] : [];
    }
}
