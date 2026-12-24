<?php

declare(strict_types=1);

namespace App\Model;

/**
 * The tokens a text-to-speech call is billed by.
 *
 * Google bills Gemini TTS for the text it reads (text input tokens) and for
 * the audio it returns (audio output tokens, 25 for each second of speech). A
 * catalog row that carries those per-token rates names the provider's audio
 * rate in `audio_tokens_per_second`. Such a row is billed by the tokens of
 * each call and never by the length of the text: the same ten seconds of
 * audio cost the same, whether they read running text or a list of numbers.
 *
 * The counts come from the best source a call has, in this order:
 *
 *   1. the tokens the provider reported (`media_usage.speech_tokens`);
 *   2. the length of the audio it returned (`media_usage.audio_seconds`) at
 *      the row's audio rate, so an answer without usage is never billed at
 *      zero;
 *   3. the characters of the text (`media_usage.characters`), an estimate for
 *      a call that has no answer: a cancelled or a detached job.
 *
 * An instance holds what one provider answer said. The provider hands it to
 * the caller ({@see \App\AI\Interface\ReportsSpeechUsageInterface}), the
 * usage writers put it into `media_usage` next to `characters`, and
 * {@see usageFor()} turns `media_usage` into the tokens of the usage row.
 */
final readonly class SpeechTokenUsage
{
    /** Key of a catalog row's JSON: audio tokens the provider counts for a second of speech. */
    public const RATE_KEY = 'audio_tokens_per_second';

    /** Key of `media_usage`: the tokens the provider reported, as `text_in` and `audio_out`. */
    public const TOKENS_KEY = 'speech_tokens';

    /** Key of `media_usage`: the length of the audio the provider returned. */
    public const SECONDS_KEY = 'audio_seconds';

    /** Key of a synthesis result (AiFacade::synthesize()): the entries above, ready for `media_usage`. */
    public const RESULT_KEY = 'speech_usage';

    /** Key of the `usage` handed to a usage row: the counts are an estimate from the text. */
    public const ESTIMATED_KEY = 'estimated';

    /**
     * Characters of running text spoken in a second. Only the estimate uses
     * it; the catalog converted Google's rates with the same figure while the
     * rows were billed per character.
     */
    private const ESTIMATE_CHARACTERS_PER_SECOND = 15.0;

    /** Characters of text in a text token, for an answer that did not count them. */
    private const CHARACTERS_PER_TEXT_TOKEN = 4.0;

    /** Set on the usage of a row that names a per-token speech model and holds no speech. */
    public const WITHOUT_SPEECH_KEY = 'without_speech';

    private const WITHOUT_SPEECH = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, self::WITHOUT_SPEECH_KEY => true];

    /**
     * What a usage row is estimated from when it reports no tokens: the text
     * around the call, its size in bytes, and a token count of the old API.
     */
    private const TEXT_KEYS = ['input_text' => true, 'input_bytes' => true, 'response_text' => true, 'response_bytes' => true, 'tokens' => true];

    public function __construct(
        public int $textIn = 0,
        public int $audioOut = 0,
        public float $audioSeconds = 0.0,
    ) {
    }

    /**
     * `usageMetadata` of a Gemini `generateContent` answer with audio output.
     *
     * `candidatesTokensDetails` and `promptTokensDetails` split the counts by
     * modality. An answer without the split has audio output and text input
     * only, so the plain counts are those.
     */
    public static function fromGemini(mixed $usageMetadata, float $audioSeconds = 0.0): self
    {
        $usage = \is_array($usageMetadata) ? $usageMetadata : [];

        return new self(
            textIn: self::ofModality($usage['promptTokensDetails'] ?? null, 'TEXT') ?? self::count($usage['promptTokenCount'] ?? 0),
            audioOut: self::ofModality($usage['candidatesTokensDetails'] ?? null, 'AUDIO') ?? self::count($usage['candidatesTokenCount'] ?? 0),
            audioSeconds: max(0.0, $audioSeconds),
        );
    }

    /**
     * The entries a usage writer adds to `media_usage` next to `characters`.
     * Empty when the provider said nothing about the call.
     *
     * @return array{speech_tokens?: array{text_in?: int, audio_out?: int}, audio_seconds?: float}
     */
    public function toMediaUsage(): array
    {
        $entries = [];
        $tokens = array_filter(['text_in' => max(0, $this->textIn), 'audio_out' => max(0, $this->audioOut)]);
        if ([] !== $tokens) {
            $entries[self::TOKENS_KEY] = $tokens;
        }
        if ($this->audioSeconds > 0.0) {
            $entries[self::SECONDS_KEY] = round($this->audioSeconds, 3);
        }

        return $entries;
    }

    /**
     * The `media_usage` entries of a synthesis result, for the writer that
     * records its usage. Empty for a provider that reports none.
     *
     * @param array<mixed> $synthesisResult the answer of AiFacade::synthesize()
     *
     * @return array<string, mixed>
     */
    public static function reportedIn(array $synthesisResult): array
    {
        $reported = $synthesisResult[self::RESULT_KEY] ?? null;

        return \is_array($reported) ? array_intersect_key($reported, [self::TOKENS_KEY => true, self::SECONDS_KEY => true]) : [];
    }

    /**
     * The `usage` of a usage row for a text-to-speech call on a row billed by
     * speech tokens: text input as prompt tokens, audio output as completion
     * tokens. A row of such a model with no speech to count gets a usage of
     * zero tokens that says so ({@see billable()}). Empty for a row of every
     * other model.
     *
     * @param array<mixed> $modelJson  the JSON of the model's catalog row
     * @param array<mixed> $mediaUsage the `media_usage` of the call
     *
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, estimated?: true, without_speech?: true}|array{}
     */
    public static function usageFor(array $modelJson, array $mediaUsage): array
    {
        $rate = $modelJson[self::RATE_KEY] ?? null;
        if (!is_numeric($rate) || (float) $rate <= 0.0 || 'per_token' !== ($modelJson['pricing_mode'] ?? 'per_token')) {
            return [];
        }

        $reported = \is_array($mediaUsage[self::TOKENS_KEY] ?? null) ? $mediaUsage[self::TOKENS_KEY] : [];
        $characters = self::count($mediaUsage['characters'] ?? 0);
        $seconds = is_numeric($mediaUsage[self::SECONDS_KEY] ?? null) ? max(0.0, (float) $mediaUsage[self::SECONDS_KEY]) : 0.0;

        $audioOut = self::count($reported['audio_out'] ?? 0);
        $estimated = false;
        if (0 === $audioOut && $seconds > 0.0) {
            $audioOut = (int) ceil($seconds * (float) $rate);
        }
        if (0 === $audioOut && $characters > 0) {
            $audioOut = (int) ceil($characters / self::ESTIMATE_CHARACTERS_PER_SECOND * (float) $rate);
            $estimated = true;
        }
        if (0 === $audioOut) {
            return self::WITHOUT_SPEECH;
        }

        $textIn = self::count($reported['text_in'] ?? 0);
        if (0 === $textIn) {
            $textIn = (int) ceil($characters / self::CHARACTERS_PER_TEXT_TOKEN);
        }
        $usage = ['prompt_tokens' => $textIn, 'completion_tokens' => $audioOut, 'total_tokens' => $textIn + $audioOut];

        return $estimated ? $usage + [self::ESTIMATED_KEY => true] : $usage;
    }

    /**
     * A usage row of a model with per-token speech rates is billed by its
     * speech, and by nothing else.
     *
     * A row without speech has nothing to bill. The chat row of a "read this
     * aloud" turn names the speech model, and so does the row the chat stream
     * writes when a job in the background makes the audio; all they hold is
     * the text of the request and of the placeholder answer. Estimated into
     * tokens, that text would be charged at the speech rates on top of the
     * row of the speech itself. Such a row keeps nothing to estimate from: it
     * counts the request and costs nothing. Every other row comes back
     * unchanged.
     *
     * @param array<mixed> $metadata the metadata of the usage row
     * @param array<mixed> $usage    the usage of the row: its own, or {@see usageFor()}
     *
     * @return array<mixed>
     */
    public static function billable(array $metadata, array $usage): array
    {
        return true === ($usage[self::WITHOUT_SPEECH_KEY] ?? false) ? array_diff_key($metadata, self::TEXT_KEYS) : $metadata;
    }

    /**
     * The tokens of one modality in a `…TokensDetails` list. Null when the
     * list does not name the modality.
     */
    private static function ofModality(mixed $details, string $modality): ?int
    {
        if (!\is_array($details)) {
            return null;
        }

        $tokens = null;
        foreach ($details as $detail) {
            if (\is_array($detail) && $modality === strtoupper((string) ($detail['modality'] ?? ''))) {
                $tokens = ($tokens ?? 0) + self::count($detail['tokenCount'] ?? 0);
            }
        }

        return $tokens;
    }

    private static function count(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
