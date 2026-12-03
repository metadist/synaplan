<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Service;

/**
 * "Try it" on the admin page: a short recording through the same request a
 * meeting makes, with the values on the page even before they are saved, so
 * an administrator hears what a quality preset or a words list changes.
 */
final readonly class SpeechTrial
{
    /** 30 s of 16 kHz mono WAV is under 1 MB; compressed audio is smaller. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private WhisperClient $whisper,
        private Settings $settings,
    ) {
    }

    /**
     * @param array<string, mixed> $values unsaved stt_url, stt_server, stt_model, stt_quality, stt_words
     *
     * @return array{text: string, dropped: string|null, language: string|null, ms: int}
     *
     * @throws \InvalidArgumentException a value or the language is not valid
     * @throws SessionException          the speech server is not set or does not answer
     */
    public function run(string $audio, string $language, array $values): array
    {
        $language = strtolower(trim($language));
        if (!SpeechLanguages::offerable($language)) {
            throw new \InvalidArgumentException(sprintf('Language "%s" is not supported.', $language));
        }
        $options = SpeechOptions::fromSettings($this->settings)->with($values);
        $url = array_key_exists('stt_url', $values) ? Settings::url((string) $values['stt_url'], 'stt_url') : null;

        $started = hrtime(true);
        $result = $this->whisper->recognize($audio, $language, $options, $url);

        return [
            'text' => $result['text'],
            'dropped' => $result['dropped'],
            'language' => $result['language'],
            'ms' => (int) round((hrtime(true) - $started) / 1_000_000),
        ];
    }
}
