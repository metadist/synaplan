<?php

declare(strict_types=1);

namespace App\AI\Interface;

use App\Model\SpeechTokenUsage;

/**
 * A text-to-speech provider that says what a call used: the tokens it
 * counted, or the length of the audio it returned.
 *
 * {@see TextToSpeechProviderInterface::synthesize()} returns a file name
 * only, so the usage of that call is asked for afterwards.
 */
interface ReportsSpeechUsageInterface
{
    /**
     * The usage of the last synthesize() or finished synthesizeStream() call,
     * handed out once. Null when the provider said nothing about it, and
     * after a call that failed.
     */
    public function takeSpeechUsage(): ?SpeechTokenUsage;
}
