<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Service;

/**
 * How one request to the speech server is made: which kind of server, the
 * model, the quality preset and the words to expect. Built from the saved
 * settings, or with the admin page's unsaved values for "Try it".
 *
 * whisper.cpp's server reads `beam_size`, `best_of` and `temperature_inc`
 * per request and ignores `model` (it loads one model at start). An
 * OpenAI-compatible API (vLLM, a cloud service) needs `model` and gets no
 * whisper.cpp fields: its accuracy is the model's.
 */
final readonly class SpeechOptions
{
    public const SERVER_WHISPER_CPP = 'whispercpp';
    public const SERVER_API = 'openai';
    public const SERVERS = [self::SERVER_WHISPER_CPP, self::SERVER_API];

    public const QUALITY_FAST = 'fast';
    public const QUALITY_BALANCED = 'balanced';
    public const QUALITY_ACCURATE = 'accurate';
    public const QUALITIES = [self::QUALITY_FAST, self::QUALITY_BALANCED, self::QUALITY_ACCURATE];

    public const DEFAULT_MODEL = 'whisper';

    /** Whisper reads at most 224 prompt tokens; this many characters stay inside that. */
    public const MAX_WORDS = 600;

    /** Five candidates per window: noticeably better on names and noise, about twice the work. */
    private const ACCURATE_BEAMS = '5';
    /** A segment this many words long made only of listed words is Whisper echoing its prompt. */
    private const ECHO_MIN_WORDS = 3;
    /** People speak two to three words a second; an answer below this lost speech. */
    private const MIN_WORDS_PER_SECOND = 1.0;
    /** A shorter window is often one short reply, so only an empty answer counts there. */
    private const MIN_CHECKED_SECONDS = 4.0;
    /** Letters of scripts written without spaces between words; not their punctuation, such as 。 */
    private const UNSPACED = '/(?=\p{L})[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}]/u';

    public function __construct(
        public string $server,
        public string $model,
        public string $quality,
        public string $words,
    ) {
    }

    public static function fromSettings(Settings $settings): self
    {
        return new self($settings->sttServer(), $settings->sttModel(), $settings->sttQuality(), $settings->sttWords());
    }

    /**
     * The same options with unsaved values from the admin page. Keys that are
     * absent keep their saved value; a value that is not valid is refused.
     *
     * @param array<string, mixed> $values stt_server, stt_model, stt_quality, stt_words
     */
    public function with(array $values): self
    {
        return new self(
            array_key_exists('stt_server', $values) ? self::server((string) $values['stt_server']) : $this->server,
            array_key_exists('stt_model', $values) ? self::model((string) $values['stt_model']) : $this->model,
            array_key_exists('stt_quality', $values) ? self::quality((string) $values['stt_quality']) : $this->quality,
            array_key_exists('stt_words', $values) ? self::words($values['stt_words']) : $this->words,
        );
    }

    public function withoutWords(): self
    {
        return new self($this->server, $this->model, $this->quality, '');
    }

    /**
     * The form fields of a transcription request, apart from the audio.
     *
     * @return array<string, string>
     */
    public function fields(string $language): array
    {
        $whisperCpp = self::SERVER_WHISPER_CPP === $this->server;
        $fields = ['model' => $this->model, 'response_format' => 'verbose_json', 'temperature' => '0'];
        if (in_array($language, SpeechLanguages::CODES, true)) {
            $fields['language'] = $language;
        } elseif (SpeechLanguages::AUTO === $language && $whisperCpp) {
            // Without it, whisper.cpp uses the language it was started with.
            $fields['language'] = SpeechLanguages::AUTO;
        }
        $prompt = $this->prompt();
        if ('' !== $prompt) {
            $fields['prompt'] = $prompt;
        }
        if ($whisperCpp && self::QUALITY_FAST === $this->quality) {
            // Greedy even on a server started with --beam-size: it searches beams whenever beam_size > 1.
            $fields['beam_size'] = '1';
            $fields['best_of'] = '1';
            $fields['temperature_inc'] = '0';
        } elseif ($whisperCpp && self::QUALITY_ACCURATE === $this->quality) {
            $fields['beam_size'] = self::ACCURATE_BEAMS;
            $fields['best_of'] = self::ACCURATE_BEAMS;
        }

        return $fields;
    }

    /**
     * Whisper sometimes writes its prompt back instead of what was said. A
     * segment of a few words made only of listed words is that echo; one
     * listed word said in a meeting is not.
     */
    public function echoesWords(string $text): bool
    {
        $said = explode(' ', self::plain($text));
        if ('' === $this->words || count($said) < self::ECHO_MIN_WORDS) {
            return false;
        }

        return [] === array_diff($said, explode(' ', self::plain($this->words)));
    }

    /**
     * Whether the words to recognise probably made Whisper skip what was said:
     * it read them as the text just before the window and left out what
     * seemed to repeat them. Then the answer is empty, or far shorter than
     * the window.
     *
     * @param float|null $seconds the window's length, if known
     */
    public function lostSpeech(string $kept, ?float $seconds): bool
    {
        if ('' === $this->words) {
            return false;
        }
        if ('' === trim($kept)) {
            return true;
        }

        return null !== $seconds && $seconds >= self::MIN_CHECKED_SECONDS
            && self::spokenWords($kept) / $seconds < self::MIN_WORDS_PER_SECOND;
    }

    /**
     * Words in a text. In scripts without spaces, such as Chinese, Japanese
     * or Thai, two characters count as one word.
     */
    public static function spokenWords(string $text): float
    {
        $unspaced = (int) preg_match_all(self::UNSPACED, $text);
        $spaced = (int) preg_match_all('/[\p{L}\p{N}]+/u', (string) preg_replace(self::UNSPACED, ' ', $text));

        return $spaced + $unspaced / 2;
    }

    public static function server(string $value): string
    {
        $value = strtolower(trim($value));
        if (!in_array($value, self::SERVERS, true)) {
            throw new \InvalidArgumentException(sprintf('Setting "stt_server" must be one of %s.', implode(', ', self::SERVERS)));
        }

        return $value;
    }

    public static function quality(string $value): string
    {
        $value = strtolower(trim($value));
        if (!in_array($value, self::QUALITIES, true)) {
            throw new \InvalidArgumentException(sprintf('Setting "stt_quality" must be one of %s.', implode(', ', self::QUALITIES)));
        }

        return $value;
    }

    /**
     * An empty field falls back to the default, so clearing it on the plugin
     * page does not block saving the other settings.
     */
    public static function model(string $value): string
    {
        $value = trim($value);
        if ('' === $value) {
            return self::DEFAULT_MODEL;
        }
        if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,127}$#', $value)) {
            throw new \InvalidArgumentException('Setting "stt_model" must be a model name such as "whisper" or "openai/whisper-large-v3-turbo".');
        }

        return $value;
    }

    /**
     * Names, products and terms, as one line: line breaks become commas and
     * control characters go.
     */
    public static function words(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Setting "stt_words" must be text.');
        }
        $value = (string) preg_replace('/\s*\R\s*/u', ', ', trim($value));
        $value = (string) preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value) > self::MAX_WORDS) {
            throw new \InvalidArgumentException(sprintf('Setting "stt_words" may be at most %d characters long.', self::MAX_WORDS));
        }

        return $value;
    }

    /**
     * Whisper reads its prompt as the end of what was said before. A list
     * without a closing full stop reads as unfinished, and Whisper may then
     * go on with the list instead of writing what is said, so it gets one.
     */
    private function prompt(): string
    {
        $words = rtrim($this->words, ' ,;:');
        if ('' === $words || preg_match('/[.!?…。！？]$/u', $words)) {
            return $words;
        }

        return $words.'.';
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N}\s]/u', ' ', mb_strtolower($text))));
    }
}
