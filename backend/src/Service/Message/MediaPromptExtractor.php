<?php

namespace App\Service\Message;

use App\AI\Exception\ProviderException;
use App\AI\StructuredOutput\JsonResponseDecoder;
use App\Entity\Message;
use App\Service\Message\Handler\ChatHandler;
use Psr\Log\LoggerInterface;

/**
 * Extracts structured media prompts (image/video/audio) via AI.
 *
 * Delegates all prompt understanding to the existing ChatHandler with the
 * configured "mediamaker" prompt so we never try to derive the text ourselves.
 */
final readonly class MediaPromptExtractor
{
    private const AUDIO_EXTRACTION_TOPIC = 'tools:mediamaker_audio_extract';

    /**
     * The mediamaker prompt's answer when the model will not write a prompt.
     * A refusal written in prose would otherwise become the prompt, and the
     * image model would paint "I'm sorry, but I can't help with that.".
     */
    private const DECLINED_MARKER = '/^DECLINED:[ \t]*(.*)$/isu';

    /** The sentence the user reads stays one short line. */
    private const DECLINED_SENTENCE_CHARS = 300;

    public function __construct(
        private ChatHandler $chatHandler,
        private LoggerInterface $logger,
        private JsonResponseDecoder $jsonDecoder = new JsonResponseDecoder(),
    ) {
    }

    /**
     * @param Message $message        Current user message
     * @param array   $thread         Conversation history
     * @param array   $classification Classification result (topic, language, etc.)
     * @param array   $options        forwarded to the prompt run; carries
     *                                `media_edit_source_name` when this turn
     *                                edits a picture from the conversation
     *
     * @return array{
     *     prompt: string,
     *     media_type: ?string,
     *     raw: string,
     *     declined?: string
     * }
     *
     * `declined` is set when the model will not write the prompt: its own
     * sentence for the user, or '' when the provider stopped the answer.
     * The prompt is then empty and nothing may be generated.
     */
    public function extract(Message $message, array $thread, array $classification, array $options = []): array
    {
        $overridePrompt = $message->getMeta('media_prompt_override');
        if ($overridePrompt) {
            $overrideType = $this->normalizeMediaType($message->getMeta('media_type'));

            return [
                'prompt' => $overridePrompt,
                'media_type' => $overrideType,
                'raw' => $overridePrompt,
            ];
        }

        // First, check if media_type was already determined by the sorter
        // This is the preferred source as it avoids relying on JSON parsing from AI
        $mediaTypeFromSorter = $classification['media_type'] ?? null;

        $rawContent = '';

        try {
            $rawContent = $this->runPrompt($message, $thread, $classification, 'mediamaker', $options);
        } catch (\Throwable $e) {
            return $this->failedExtraction($e, $message, $mediaTypeFromSorter);
        }

        $normalized = $this->normalizeContent($rawContent);
        $decoded = $this->decodeJson($normalized);

        $declined = $this->declinedSentence($normalized, $decoded);
        if (null !== $declined) {
            return $this->declinedResult($message, $mediaTypeFromSorter, $normalized, $declined);
        }

        $prompt = '';
        $mediaType = null;
        $mediaTypeFromJson = null;

        if (is_array($decoded)) {
            // AI returned JSON - extract prompt and optionally media type
            $prompt = trim((string) ($decoded['BTEXT'] ?? $decoded['prompt'] ?? $decoded['text'] ?? ''));
            $mediaTypeFromJson = $this->normalizeMediaType($decoded['BMEDIA'] ?? $decoded['media'] ?? null);
            $mediaType = $mediaTypeFromJson;
        }

        // Use media type from sorter as primary source (more reliable)
        // Only fall back to JSON-parsed media type if sorter didn't provide one
        if (null !== $mediaTypeFromSorter) {
            $mediaType = $mediaTypeFromSorter;
            $this->logger->info('MediaPromptExtractor: Using media_type from sorter', [
                'media_type' => $mediaType,
            ]);
        } elseif (null === $mediaType) {
            $inferredMediaType = $this->inferMediaTypeFromMessageText($message->getText());
            if (null !== $inferredMediaType) {
                $mediaType = $inferredMediaType;
                $this->logger->info('MediaPromptExtractor: Inferred media_type from message text', [
                    'media_type' => $mediaType,
                ]);
            }
        }

        $usingJson = is_array($decoded);

        if ('' === $prompt) {
            // AI returned plain text (not JSON) - use as prompt directly
            $prompt = '' !== $normalized ? $normalized : $message->getText();
        }

        // Only force audio extraction if:
        // 1. We didn't get JSON (so mediamaker prompt didn't follow format)
        // 2. Media type is explicitly audio OR message clearly indicates audio
        // 3. Media type is not already set to something else (image/video)
        if ($this->shouldForceAudioExtraction($mediaType, $message) && (!$usingJson || null === $mediaTypeFromJson)) {
            $this->logger->info('MediaPromptExtractor: Triggering audio-only extraction fallback');
            try {
                $audioContent = $this->runPrompt($message, $thread, $classification, self::AUDIO_EXTRACTION_TOPIC);
                $audioContent = trim($this->normalizeContent($audioContent));
                if ('' !== $audioContent) {
                    $prompt = $audioContent;
                    $mediaType = 'audio';
                }
            } catch (\Throwable $e) {
                $this->logger->warning('MediaPromptExtractor: Audio-only extraction fallback failed', [
                    'error' => $e->getMessage(),
                    'message_id' => $message->getId(),
                ]);
            }
        }

        $this->logger->info('MediaPromptExtractor: Prompt extracted', [
            'prompt_preview' => mb_substr($prompt, 0, 120),
            'media_type' => $mediaType,
            'raw_length' => strlen($normalized),
        ]);

        return [
            'prompt' => $prompt,
            'media_type' => $mediaType,
            'raw' => $normalized,
        ];
    }

    private function normalizeContent(string $content): string
    {
        $content = trim($content);

        if ('' === $content) {
            return '';
        }

        if (str_starts_with($content, '```')) {
            $content = (string) preg_replace('/^```(?:json)?\s*/i', '', $content);
            $content = (string) preg_replace('/\s*```$/', '', $content);
            $content = trim($content);
        }

        return $content;
    }

    /**
     * The sentence after the marker, cut to its first line. Null when the
     * answer is a prompt. The marker may come bare or, from a model that
     * keeps the JSON shape, as the prompt field.
     *
     * @param array<string, mixed>|null $decoded
     */
    private function declinedSentence(string $content, ?array $decoded): ?string
    {
        $jsonPrompt = $decoded['BTEXT'] ?? $decoded['prompt'] ?? $decoded['text'] ?? null;
        if (1 !== preg_match(self::DECLINED_MARKER, $content, $matches)
            && (!is_string($jsonPrompt) || 1 !== preg_match(self::DECLINED_MARKER, trim($jsonPrompt), $matches))) {
            return null;
        }

        $firstLine = trim(preg_split('/\R/u', trim($matches[1]))[0] ?? '');

        return mb_substr($firstLine, 0, self::DECLINED_SENTENCE_CHARS);
    }

    /**
     * The prompt call failed. A provider filter that stopped it declines
     * the request; any other failure falls back to the message text.
     *
     * @return array{prompt: string, media_type: ?string, raw: string, declined?: string}
     */
    private function failedExtraction(\Throwable $e, Message $message, ?string $mediaTypeFromSorter): array
    {
        if ($e instanceof ProviderException && $this->isBlocked($e)) {
            return $this->declinedResult($message, $mediaTypeFromSorter, '', '');
        }

        $this->logger->warning('MediaPromptExtractor: ChatHandler extraction failed, using fallback', [
            'error' => $e->getMessage(),
            'message_id' => $message->getId(),
        ]);

        return [
            'prompt' => $message->getText(),
            'media_type' => $mediaTypeFromSorter ?? $this->inferMediaTypeFromMessageText($message->getText()),
            'raw' => '',
        ];
    }

    /**
     * The request was declined, by the prompt model or by the provider's
     * filter: no prompt, so nothing is generated.
     *
     * @return array{prompt: string, media_type: ?string, raw: string, declined: string}
     */
    private function declinedResult(Message $message, ?string $mediaTypeFromSorter, string $raw, string $sentence): array
    {
        $this->logger->info('MediaPromptExtractor: the request was declined, nothing is generated', [
            'message_id' => $message->getId(),
            'own_sentence' => '' !== $sentence,
        ]);

        return [
            'prompt' => '',
            'media_type' => $mediaTypeFromSorter ?? $this->inferMediaTypeFromMessageText($message->getText()),
            'raw' => $raw,
            'declined' => $sentence,
        ];
    }

    private function isBlocked(ProviderException $e): bool
    {
        $blockReason = $e->getContext()['block_reason'] ?? null;

        return is_string($blockReason) && '' !== $blockReason;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $content): ?array
    {
        return $this->jsonDecoder->decode($content)->data;
    }

    private function normalizeMediaType(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        return match ($value) {
            'audio', 'audiodatei', 'audiofile', 'sprachnachricht', 'sprachdatei', 'voice', 'voice note', 'speech', 'sound', 'tts', 'text2sound', 'mp3', 'wav', 'ogg' => 'audio',
            'video', 'vid', 'text2vid' => 'video',
            'image', 'img', 'picture', 'pic', 'text2pic' => 'image',
            default => null,
        };
    }

    private function runPrompt(Message $message, array $thread, array $classification, string $topic, array $options = []): string
    {
        $promptClassification = $classification;
        $promptClassification['topic'] = $topic;
        $promptClassification['intent'] = 'image_generation';

        $language = $promptClassification['language'] ?? $message->getLanguage();
        $promptClassification['language'] = $language && 'NN' !== $language ? $language : 'en';

        unset(
            $promptClassification['model_id'],
            $promptClassification['override_model_id'],
            $promptClassification['provider'],
            $promptClassification['model_name']
        );

        $response = $this->chatHandler->handle($message, $thread, $promptClassification, null, $options);

        return (string) ($response['content'] ?? '');
    }

    private function shouldForceAudioExtraction(?string $mediaType, Message $message): bool
    {
        if ('audio' === $mediaType) {
            return true;
        }

        $text = $message->getText();

        return $this->isAudioIntentText($text);
    }

    private function inferMediaTypeFromMessageText(string $text): ?string
    {
        if ($this->isVideoIntentText($text)) {
            return 'video';
        }

        if ($this->isAudioIntentText($text)) {
            return 'audio';
        }

        return null;
    }

    private function isVideoIntentText(string $text): bool
    {
        return (bool) preg_match(
            '/\b(video|vid|film|clip|animation|animat(?:e|ed|ion)|movie|bewegte?\s*bild(?:er)?|bewegt\w*|kurzfilm|short\s*film|reel|motion|gif)\b/i',
            $text
        );
    }

    private function isAudioIntentText(string $text): bool
    {
        return (bool) preg_match(
            '/(audiodatei|audiofile|audio|tonspur|sprachnachricht|sprachdatei|sound|sprach[a-z]*|voice(?:\s?note)?|tts|sprich|sage|lies|vorlesen|vortragen|mp3|wav|ogg|musik|music)/i',
            $text
        );
    }
}
