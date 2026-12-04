<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Speech-to-text over the OpenAI transcription API: whisper.cpp's
 * `whisper-server`, vLLM, or a cloud service, with filters against what
 * Whisper invents on silence. Replaced by Synaplan's own Whisper provider
 * once Synaplan has its server mode.
 */
final readonly class WhisperClient
{
    private const TIMEOUT_SECONDS = 60;
    private const NO_SPEECH_LIMIT = 0.6;
    private const LOW_CONFIDENCE_LIMIT = -1.0;
    private const WAV_HEADER_BYTES = 44;

    /** Phrases Whisper invents on silence or noise, compared in lower case without punctuation. */
    private const HALLUCINATIONS = [
        'untertitel im auftrag des zdf',
        'untertitel der amaraorg community',
        'untertitelung des zdf',
        'vielen dank fürs zuschauen',
        'danke fürs zuschauen',
        'bis zum nächsten mal',
        'amen',
        'tschüss',
        'thank you for watching',
        'thanks for watching',
        'subtitles by the amaraorg community',
        'sous-titrage société radio-canada',
        'gracias por ver el video',
    ];

    public function __construct(
        private HttpClientInterface $http,
        private Settings $settings,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Recognised text of one window, why nothing was kept (`no_speech`: the
     * server heard none; `hallucination`: only filtered phrases), where the
     * last kept speech ends and where each kept phrase ends (the speech
     * server splits at short pauses), in ms from the start of the window,
     * and the language the server names, if it does.
     *
     * @param SpeechOptions|null $options null: the saved settings
     * @param string|null        $url     null: the saved server; else a server typed on the admin page,
     *                                    which gets the saved API key only on the saved server's host
     *
     * @return array{text: string, dropped: string|null, speechEndMs: int|null, segmentEndsMs: list<int>, language: string|null}
     */
    public function recognize(string $audio, string $language, ?SpeechOptions $options = null, ?string $url = null): array
    {
        $saved = $this->settings->sttUrl();
        $base = $url ?? $saved;
        if ('' === $base) {
            throw new SessionException('not_configured', 'No speech-to-text server is set.', 503);
        }
        $headers = null === $url || self::sameServer($url, $saved) ? $this->authorization() : [];
        $options ??= SpeechOptions::fromSettings($this->settings);

        $body = $this->transcribe($base, $headers, $audio, $options->fields($language));
        [$result, $echoed] = $this->filter($body, $options);
        if (!$echoed && !$options->lostSpeech($result['text'], self::seconds($body, $audio))) {
            return $result;
        }

        // The words to recognise can make Whisper skip what was said, and a
        // segment dropped as their echo may have been said: ask once without
        // them, and keep whichever answer holds more speech.
        $plain = $options->withoutWords();
        try {
            [$retry] = $this->filter($this->transcribe($base, $headers, $audio, $plain->fields($language)), $plain);
        } catch (SessionException) {
            return $result;
        }
        if (SpeechOptions::spokenWords($retry['text']) <= SpeechOptions::spokenWords($result['text'])) {
            return $result;
        }
        $this->logger->info('synascriber: the words to recognise cost a window speech; kept the answer without them');

        return $retry;
    }

    /**
     * @param list<string>          $headers
     * @param array<string, string> $fields
     *
     * @return array<mixed>
     */
    private function transcribe(string $base, array $headers, string $audio, array $fields): array
    {
        $wav = str_starts_with($audio, 'RIFF');
        $form = new FormDataPart([
            'file' => new DataPart($audio, $wav ? 'window.wav' : 'window.ogg', $wav ? 'audio/wav' : 'audio/ogg'),
            ...$fields,
        ]);

        try {
            $response = $this->http->request('POST', $base.'/v1/audio/transcriptions', [
                'timeout' => self::TIMEOUT_SECONDS,
                'headers' => [...$form->getPreparedHeaders()->toArray(), ...$headers],
                'body' => $form->bodyToIterable(),
            ]);
            $body = $response->toArray(false);
            $status = $response->getStatusCode();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('synascriber: speech server not reachable', ['error' => $e->getMessage()]);
            throw new SessionException('stt_unreachable', 'The speech-to-text server did not answer.', 502);
        }
        if ($status >= 400) {
            throw new SessionException('stt_error', sprintf('The speech-to-text server answered %d.', $status), 502);
        }

        return $body;
    }

    /**
     * The window's length: as the server reports it in `verbose_json`, else
     * from a WAV header, else unknown.
     *
     * @param array<mixed> $body
     */
    private static function seconds(array $body, string $audio): ?float
    {
        if (is_numeric($body['duration'] ?? null)) {
            return (float) $body['duration'];
        }
        $rate = str_starts_with($audio, 'RIFF') && strlen($audio) > self::WAV_HEADER_BYTES ? unpack('V', substr($audio, 28, 4)) : false;
        if (false === $rate || !is_int($rate[1] ?? null) || $rate[1] <= 0) {
            return null;
        }

        return (strlen($audio) - self::WAV_HEADER_BYTES) / $rate[1];
    }

    /**
     * whisper.cpp and vLLM answer `/health`. A cloud API has no such route,
     * but every OpenAI-style API lists its models for the same key.
     */
    public function healthy(): bool
    {
        $base = $this->settings->sttUrl();
        if ('' === $base) {
            return false;
        }
        $path = SpeechOptions::SERVER_API === $this->settings->sttServer() ? '/v1/models' : '/health';
        try {
            return 200 === $this->http->request('GET', $base.$path, ['timeout' => 5, 'headers' => $this->authorization()])->getStatusCode();
        } catch (ExceptionInterface) {
            return false;
        }
    }

    /**
     * Same scheme, host and port: the saved API key may go there.
     */
    private static function sameServer(string $url, string $saved): bool
    {
        $origin = static function (string $address): ?string {
            $parts = parse_url($address);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return null;
            }
            $scheme = strtolower($parts['scheme']);

            return sprintf('%s://%s:%d', $scheme, strtolower($parts['host']), $parts['port'] ?? ('https' === $scheme ? 443 : 80));
        };

        return null !== $origin($url) && $origin($url) === $origin($saved);
    }

    /**
     * @return list<string>
     */
    private function authorization(): array
    {
        $key = $this->settings->sttApiKey();

        return '' === $key ? [] : ['Authorization: Bearer '.$key];
    }

    /**
     * The kept text, and whether a segment went as an echo of the words.
     *
     * @param array<mixed> $body
     *
     * @return array{0: array{text: string, dropped: string|null, speechEndMs: int|null, segmentEndsMs: list<int>, language: string|null}, 1: bool}
     */
    private function filter(array $body, SpeechOptions $options): array
    {
        $segments = is_array($body['segments'] ?? null) ? $body['segments'] : [['text' => $body['text'] ?? '']];
        $kept = '';
        $heard = false;
        $echoed = false;
        $ends = [];
        foreach ($segments as $segment) {
            if (!is_array($segment)) {
                continue;
            }
            // Whisper ends segments inside words too; a new word starts with a
            // space in the raw text, so join raw and only clean up afterwards.
            $raw = (string) ($segment['text'] ?? '');
            $text = trim($raw);
            $noSpeech = (float) ($segment['no_speech_prob'] ?? 0.0);
            $logProb = (float) ($segment['avg_logprob'] ?? 0.0);
            if ('' === $text || ($noSpeech > self::NO_SPEECH_LIMIT && $logProb < self::LOW_CONFIDENCE_LIMIT)) {
                continue;
            }
            $heard = true;
            if ($this->isHallucination($text) || $this->isRepetition($text)) {
                continue;
            }
            if ($options->echoesWords($text)) {
                $echoed = true;

                continue;
            }
            $kept .= $raw;
            if (is_numeric($segment['end'] ?? null)) {
                $ends[] = (int) round((float) $segment['end'] * 1000);
            }
        }

        $kept = (string) preg_replace('/\s+/u', ' ', $kept);
        $kept = trim((string) preg_replace('/\s+([,.;:!?])/u', '$1', $kept));
        $dropped = '' !== $kept ? null : ($heard ? 'hallucination' : 'no_speech');

        sort($ends);
        $ends = '' !== $kept ? array_values(array_unique($ends)) : [];

        $language = $body['language'] ?? null;

        return [[
            'text' => $kept,
            'dropped' => $dropped,
            'speechEndMs' => [] !== $ends ? max($ends) : null,
            'segmentEndsMs' => $ends,
            'language' => is_string($language) && '' !== $language ? $language : null,
        ], $echoed];
    }

    private function isHallucination(string $text): bool
    {
        $plain = trim((string) preg_replace('/[^\p{L}\p{N} \-]/u', '', mb_strtolower($text)));
        if ('' === $plain) {
            return true;
        }
        foreach (self::HALLUCINATIONS as $phrase) {
            if (str_contains($plain, $phrase) && mb_strlen($plain) <= mb_strlen($phrase) + 12) {
                return true;
            }
        }

        return false;
    }

    private function isRepetition(string $text): bool
    {
        $words = preg_split('/\s+/u', mb_strtolower($text)) ?: [];

        return count($words) >= 8 && count(array_unique($words)) <= 2;
    }
}
