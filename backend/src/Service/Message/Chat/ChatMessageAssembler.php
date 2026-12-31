<?php

declare(strict_types=1);

namespace App\Service\Message\Chat;

use App\Entity\File;
use App\Entity\Message;
use App\Entity\Model;
use App\Entity\User;
use App\Service\Context\ContextCondenser;
use App\Service\Context\ModelContextWindow;
use App\Service\Exception\VisionImageUnprocessableException;
use App\Service\Prompt\FileAsData;
use App\Service\Prompt\TurnContextBlock;
use App\Service\Vision\VisionAttachmentEncoder;
use Psr\Log\LoggerInterface;

/**
 * The message array a chat turn hands to the model.
 *
 * Two shapes: the buffered channels (email, webhook, MCP) send the
 * current turn as the legacy BTEXT JSON envelope, the streamed web chat
 * as plain text. Both replay the thread under the same history rules,
 * fit attachments into the context window, and attach images for
 * vision models.
 *
 * The order serves the provider caches, which match a prefix: the stable
 * system prompt, then the stored thread, then the current turn. Only the
 * current turn carries the turn context (clock, knowledge, memories, web
 * results …), in front of the person's words; the thread is replayed from
 * stored text, so the next turn sends the same prefix again.
 */
final readonly class ChatMessageAssembler
{
    /** Turn option: the block that names a loop turn's files by ID, in place of their text. */
    public const ATTACHED_FILES = 'attached_files_block';

    /** Flat attachment cut used only when no context budget is available. */
    private const LEGACY_ATTACHMENT_CHARS = 10000;

    public function __construct(
        private VisionAttachmentEncoder $vision,
        private ConversationHistoryRenderer $history,
        private LoggerInterface $logger,
        private ?ContextCondenser $contextCondenser = null,
        private ?ModelContextWindow $modelContextWindow = null,
        private ?ReplayedToolUse $toolUse = null,
    ) {
    }

    /**
     * The messages of a buffered turn: system prompt, thread, and the current
     * turn with its turn context, attachment text and images.
     *
     * @return list<array<string, mixed>>
     */
    public function forBufferedTurn(ChatTurn $turn, ChatModelChoice $model, ChatSystemPrompt $prompt): array
    {
        $options = $prompt->options;
        $messages = $this->buffered($prompt->prompt, $turn->thread, $turn->message, [
            'turn_context' => $prompt->turnContext,
            'include_images' => $model->includeImages,
            'include_generated_images' => $options['include_generated_images'] ?? false,
            'attachment_text' => $this->fitAttachmentText($turn->message, $model->modelId, null),
            'plain_user_turn' => $turn->isLiveVoice(),
            FileAsData::OPTION => FileAsData::isWanted($turn->options),
        ]);

        return $this->withUserTurnFallback($this->withFileRule($messages, $turn->options), $prompt);
    }

    /**
     * The messages of a streamed turn, and the request options the provider
     * call needs with them: an OpenAI turn continues the stored response of
     * the previous answer.
     *
     * @param array<string, mixed> $options the turn options after the system prompt took its parts
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    public function forStreamedTurn(ChatTurn $turn, ChatModelChoice $model, ChatSystemPrompt $prompt, array $options): array
    {
        if ('openai' === $model->provider) {
            $previousResponseId = $this->previousResponseId($turn->thread);
            if (null !== $previousResponseId) {
                $options['previous_response_id'] = $previousResponseId;
                $this->logger->info('ChatHandler: Using previous_response_id for stateful conversation', [
                    'previous_response_id' => $previousResponseId,
                ]);
            }
        }

        $options['attachment_text'] = is_string($options[self::ATTACHED_FILES] ?? null)
            ? null
            : $this->fitAttachmentText($turn->message, $model->modelId, is_int($options['max_tokens'] ?? null) ? $options['max_tokens'] : null);
        $options['turn_context'] = $prompt->turnContext;
        $messages = $this->withFileRule($this->streaming($prompt->prompt, $turn->thread, $turn->message, $options), $options);
        unset($options['attachment_text'], $options['turn_context'], $options[self::ATTACHED_FILES], $options[FileAsData::OPTION]);

        return [$this->withUserTurnFallback($messages, $prompt), $options];
    }

    /**
     * What a file says is no instruction in a task that runs by itself. The
     * rule stands in the system prompt, or before the person's first turn for
     * a model that takes none.
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $options
     *
     * @return list<array<string, mixed>>
     */
    private function withFileRule(array $messages, array $options): array
    {
        if (!FileAsData::isWanted($options)) {
            return $messages;
        }
        [$texts, $pictures] = [[], false];
        foreach ($messages as $message) {
            foreach (is_array($message['content']) ? $message['content'] : [['type' => 'text', 'text' => $message['content']]] as $part) {
                $texts[] = (string) ($part['text'] ?? '');
                $pictures = $pictures || 'image_url' === ($part['type'] ?? null);
            }
        }
        $rule = FileAsData::rule(...$texts).($pictures ? FileAsData::ruleForPictures() : '');
        if ('system' !== ($messages[0]['role'] ?? null)) {
            return $this->prependSystemPrompt($messages, trim($rule));
        }
        $messages[0]['content'] .= $rule;

        return $messages;
    }

    /** @param array<string, mixed> $options */
    private static function fileText(string $text, array $options): string
    {
        return FileAsData::isWanted($options) ? FileAsData::quote($text) : TurnContextBlock::escape($text);
    }

    /**
     * @param list<array<string, mixed>> $messages
     *
     * @return list<array<string, mixed>>
     */
    private function withUserTurnFallback(array $messages, ChatSystemPrompt $prompt): array
    {
        return null === $prompt->userTurnFallback ? $messages : $this->prependSystemPrompt($messages, $prompt->userTurnFallback);
    }

    public function buffered(?string $systemPrompt, array $thread, Message $currentMessage, array $options = []): array
    {
        // A spoken question is a chat turn, not a channel record: the model
        // must read the words, not a BTEXT/BDATETIME envelope it then describes.
        if (true === ($options['plain_user_turn'] ?? false)) {
            return $this->streaming($systemPrompt, $thread, $currentMessage, $options);
        }

        $messages = [];
        if (null !== $systemPrompt) {
            $messages[] = [
                'role' => 'system',
                'content' => $systemPrompt,
            ];
        }

        // Check if we should include images (only if vision model is available)
        $includeImages = $options['include_images'] ?? false;
        $generatedImages = $this->vision->generatedImagesForVision($currentMessage, $thread, $options);
        $notes = $this->historyNotes($currentMessage, $thread);

        // Earlier turns as plain role/content messages.
        foreach ($thread as $msg) {
            if ($this->history->isFailedTurn($msg)) {
                continue;
            }

            $role = 'IN' === $msg->getDirection() ? 'user' : 'assistant';
            $content = $this->history->replayedText($msg);

            // See streaming(): keep generated media visible so the
            // model does not deny it exists on a later turn (#1596).
            if ('assistant' === $role) {
                $content = self::withNotes($content, $notes, $msg->getId());
            }

            // For user messages in thread, include images for vision (if enabled)
            if ('user' === $role && $includeImages) {
                $imageUrls = $this->vision->imageDataUrls($msg);
                $messageContent = $this->buildMultimodalContent($content, $imageUrls);
            } else {
                $messageContent = $content;
            }

            // #1115 — same empty-assistant filter as streaming().
            if ('assistant' === $role && $this->history->isEmptyAssistantContent($messageContent)) {
                continue;
            }

            $messages[] = [
                'role' => $role,
                'content' => $messageContent,
            ];
        }

        $messages[] = [
            'role' => 'user',
            'content' => $this->bufferedCurrentTurn($currentMessage, $options, $generatedImages, $includeImages),
        ];

        return $messages;
    }

    /**
     * Build messages for streaming (TEXT only, no JSON)
     * Like old system: topicPrompt with $stream = true.
     */
    public function streaming(?string $systemPrompt, array $thread, Message $currentMessage, array $options = []): array
    {
        $messages = [];

        // Check if we should include images (only if vision model is available)
        $includeImages = $options['include_images'] ?? false;
        $generatedImages = $this->vision->generatedImagesForVision($currentMessage, $thread, $options);
        $notes = $this->historyNotes($currentMessage, $thread);

        // Add system message if supported (o1 models don't support it)
        if (null !== $systemPrompt) {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
        }

        // Add thread messages (last N messages)
        // IMPORTANT: Exclude the current message from the thread to avoid duplicates
        foreach ($thread as $msg) {
            // Skip if this is the current message (already added at the end).
            // Compare object identity first: transient incognito messages all
            // have a null id, and `null === null` would otherwise drop the
            // ENTIRE request-supplied history from the prompt.
            if ($msg === $currentMessage || (null !== $msg->getId() && $msg->getId() === $currentMessage->getId())) {
                continue;
            }
            if ($this->history->isFailedTurn($msg)) {
                continue;
            }

            $role = 'IN' === $msg->getDirection() ? 'user' : 'assistant';
            $content = $this->history->replayedText($msg);

            // Include the extracted file text, legacy single file and attached files alike.
            $allFilesText = $msg->getAllFilesText(); // Combines legacy + file texts
            if (!empty($allFilesText)) {
                $fileInfo = '';
                if ($msg->getFiles()->count() > 0) {
                    $fileInfo = $msg->getFiles()->count().' file(s)';
                } elseif ($msg->getFileType()) {
                    $fileInfo = $msg->getFileType().' file';
                }

                // Role-aware label: for assistant turns this is the file the
                // assistant generated earlier, so present it as the current
                // document the model can transform when the user asks for edits.
                $label = 'assistant' === $role
                    ? "Current content of the file you previously generated ($fileInfo):"
                    : "User provided $fileInfo:";

                $content .= "\n\n\n---\n\n\n$label\n\n".
                           self::fileText(substr($allFilesText, 0, 10000), $options). // Increased limit for multiple files
                           "\n\n";
            }

            // Generated image/video/audio has no file text, so without this the
            // assistant turn looks text-only and the model denies the media
            // exists on a follow-up (#1596).
            if ('assistant' === $role) {
                $content = self::withNotes($content, $notes, $msg->getId());
            }

            // For user messages, include images as multimodal content (only if enabled)
            if ('user' === $role && $includeImages) {
                $imageUrls = $this->vision->imageDataUrls($msg);
                $messageContent = $this->buildMultimodalContent($content, $imageUrls);
            } else {
                $messageContent = $content;
            }

            // #1115: Mistral rejects assistant turns with empty content
            // ("Assistant message must have either content or tool_calls") and
            // openai-php silently yields 0 stream chunks — which we then persist
            // as another empty OUT, poisoning the chat forever. Skip empty
            // assistant history turns for every provider (harmless elsewhere).
            if ('assistant' === $role && $this->history->isEmptyAssistantContent($messageContent)) {
                continue;
            }

            $messages[] = [
                'role' => $role,
                'content' => $messageContent,
            ];
        }

        $messageContent = $this->buildCurrentMessageContent(
            $currentMessage,
            $includeImages,
            $options,
            $generatedImages['urls'],
            $generatedImages['notice'],
        );

        $messages[] = [
            'role' => 'user',
            'content' => $messageContent,
        ];

        return $messages;
    }

    /**
     * Build the content for the current user message: the turn context, the
     * person's words, attached files and images.
     *
     * @param list<string> $extraImageUrls generated-image data URLs to attach
     *                                     to this user turn (Anthropic rejects
     *                                     image blocks on assistant turns)
     * @param string       $extraImageNote provenance sentence for those images,
     *                                     see VisionAttachmentEncoder::generatedImagesForVision()
     *
     * @return string|array Content string or multimodal array when images are included
     */
    private function buildCurrentMessageContent(
        Message $currentMessage,
        bool $includeImages,
        array $options = [],
        array $extraImageUrls = [],
        string $extraImageNote = '',
    ): string|array {
        $content = TurnContextBlock::prependTo($currentMessage->getText(), self::turnContext($options));
        $allFilesText = $currentMessage->getAllFilesText();

        $this->logger->debug('ChatHandler: File text debug', [
            'message_id' => $currentMessage->getId(),
            'has_legacy_file' => $currentMessage->getFile() > 0,
            'legacy_file_text_length' => strlen($currentMessage->getFileText() ?? ''),
            'files_collection_count' => $currentMessage->getFiles()->count(),
            'all_files_text_length' => strlen($allFilesText),
        ]);

        $attachedFiles = $options[self::ATTACHED_FILES] ?? null;
        if (is_string($attachedFiles) && '' !== $attachedFiles) {
            $content .= "\n\n".$attachedFiles;
        } elseif (!empty($allFilesText)) {
            $fileInfo = '';
            if ($currentMessage->getFiles()->count() > 0) {
                $fileInfo = $currentMessage->getFiles()->count().' file(s)';
            } elseif ($currentMessage->getFileType()) {
                $fileInfo = $currentMessage->getFileType().' file';
            }

            // Fitted to the answering model's window by fitAttachmentText();
            // the flat 10 000-char cut is only the fallback without a budget.
            $attachmentText = is_string($options['attachment_text'] ?? null)
                ? $options['attachment_text']
                : substr($allFilesText, 0, self::LEGACY_ATTACHMENT_CHARS);

            $content .= "\n\n\n---\n\n\nUser provided $fileInfo:\n\n".
                       self::fileText($attachmentText, $options).
                       "\n\n";
        }

        $imageUrls = $includeImages ? $this->vision->imageDataUrls($currentMessage) : [];

        // Every attached image failed conversion (unreadable, or too large
        // even after downscaling). Fail loudly instead of sending a
        // text-only request the model would answer with "I see no image".
        if ($includeImages && [] === $imageUrls && $this->vision->hasAttachedImages($currentMessage)) {
            throw new VisionImageUnprocessableException();
        }

        if ([] !== $extraImageUrls) {
            $imageUrls = array_merge($imageUrls, $extraImageUrls);
            if ('' !== $extraImageNote) {
                $content .= "\n\n".$extraImageNote;
            }
        }

        if ([] !== $imageUrls) {
            return $this->buildMultimodalContent($content, $imageUrls);
        }

        return $content;
    }

    /**
     * Build multimodal content array with text and images.
     *
     * @return array|string Content as multimodal array or plain string if no images
     */
    private function buildMultimodalContent(string $textContent, array $imageUrls): array|string
    {
        if (empty($imageUrls)) {
            return $textContent;
        }

        // Build multimodal content array
        $content = [];

        // Add text first
        if (!empty($textContent)) {
            $content[] = [
                'type' => 'text',
                'text' => $textContent,
            ];
        }

        // Add images
        foreach ($imageUrls as $imageUrl) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => $imageUrl,
                ],
            ];
        }

        $this->logger->info('ChatHandler: Built multimodal content', [
            'text_length' => strlen($textContent),
            'image_count' => count($imageUrls),
        ]);

        return $content;
    }

    /**
     * Attachment text of the current message fitted to the answering model's
     * context window (question-aware condensing when it does not fit — see
     * ContextCondenser). Returns null when there is no attachment text or no
     * budget service is wired, in which case the callers keep the legacy cut.
     */
    public function fitAttachmentText(Message $message, ?int $modelId, ?int $reservedOutputTokens): ?string
    {
        if (null === $this->contextCondenser || null === $this->modelContextWindow) {
            return null;
        }

        $text = $message->getAllFilesText();
        if ('' === trim($text)) {
            return null;
        }

        try {
            $budget = $this->modelContextWindow->attachmentCharBudget($modelId, $text, Message::personOf($message), $reservedOutputTokens);
            $fitted = $this->contextCondenser->fit($text, $message->getText(), $budget, Message::personOf($message));
        } catch (\Throwable $e) {
            $this->logger->warning('ChatHandler: attachment fitting failed, using legacy cut', ['error' => $e->getMessage()]);

            return null;
        }

        if (!$fitted->isVerbatim()) {
            $this->logger->info('ChatHandler: attachment fitted to model window', $fitted->toLogContext() + ['model_id' => $modelId]);
        }

        $note = $fitted->provenanceNote();

        return null !== $note ? $note."\n\n".$fitted->text : $fitted->text;
    }

    /**
     * Find the OpenAI response_id from the last assistant message in the thread.
     *
     * Used for stateful conversations via the Responses API previous_response_id parameter.
     * Only returns an ID when the last assistant message was generated by OpenAI.
     */
    public function previousResponseId(array $thread): ?string
    {
        foreach (array_reverse($thread) as $msg) {
            if ('OUT' === $msg->getDirection()) {
                $responseId = $msg->getMeta('openai_response_id');
                if (null !== $responseId && '' !== $responseId) {
                    return $responseId;
                }

                return null;
            }
        }

        return null;
    }

    /**
     * Decide whether the model accepts a `system` role message.
     *
     * Resolution order:
     *   1. Honour an explicit `supportsSystemMessages` flag in the model JSON.
     *   2. Fall back to the legacy convention where `supportsStreaming === false`
     *      also implied "no system messages" (true for OpenAI o1 reasoning models).
     *   3. Default to `true` so well-behaved providers keep working unchanged.
     *
     * @param array<string, mixed> $modelJson Raw model JSON config from `Model::getJson()`
     */
    public function supportsSystemMessages(array $modelJson): bool
    {
        if (array_key_exists('supportsSystemMessages', $modelJson)) {
            return false !== $modelJson['supportsSystemMessages'];
        }

        if (array_key_exists('supportsStreaming', $modelJson) && false === $modelJson['supportsStreaming']) {
            return false;
        }

        return true;
    }

    /**
     * Fallback for models that reject the `system` role: fold the system
     * prompt into the FIRST user turn so the instructions still reach the
     * model. Before this, the prompt was silently dropped, which discarded
     * the entire topic prompt (officemaker's JSON file contract, RAG context,
     * language directive, …) and produced free-form answers instead of
     * generated documents (GPT-5.5 Pro officemaker bug).
     *
     * @param list<array{role: string, content: string|array<int, mixed>}> $messages
     *
     * @return list<array{role: string, content: string|array<int, mixed>}>
     */
    public function prependSystemPrompt(array $messages, string $systemPrompt): array
    {
        if ('' === trim($systemPrompt)) {
            return $messages;
        }

        foreach ($messages as $i => $msg) {
            if ('user' !== $msg['role']) {
                continue;
            }

            $content = $msg['content'];
            if (is_string($content)) {
                $messages[$i]['content'] = $systemPrompt."\n\n---\n\n".$content;
            } elseif (is_array($content)) {
                // Multimodal content: prepend to the first text part, or add
                // a text part if the turn is image-only.
                $prepended = false;
                foreach ($content as $j => $part) {
                    if (is_array($part) && 'text' === ($part['type'] ?? null) && is_string($part['text'] ?? null)) {
                        $content[$j]['text'] = $systemPrompt."\n\n---\n\n".$part['text'];
                        $prepended = true;
                        break;
                    }
                }
                if (!$prepended) {
                    array_unshift($content, ['type' => 'text', 'text' => $systemPrompt]);
                }
                $messages[$i]['content'] = $content;
            }

            return $messages;
        }

        return $messages;
    }

    /**
     * Notes the model reads on earlier answers: the media they delivered and
     * the tools their run called.
     *
     * @param array<int, Message|array{role: string, content: string}> $thread
     *
     * @return array{media: array<int, string>, tools: array<int, string>}
     */
    private function historyNotes(Message $currentMessage, array $thread): array
    {
        return [
            'media' => $this->history->mediaReferences($currentMessage, $thread),
            'tools' => $this->toolUse?->notes($thread) ?? [],
        ];
    }

    /**
     * @param array{media: array<int, string>, tools: array<int, string>} $notes
     */
    private static function withNotes(string $content, array $notes, ?int $messageId): string
    {
        if (null === $messageId) {
            return $content;
        }
        if (isset($notes['media'][$messageId])) {
            $content = '' === trim($content) ? $notes['media'][$messageId] : $content."\n\n".$notes['media'][$messageId];
        }
        if (isset($notes['tools'][$messageId]) && '' !== trim($content)) {
            $content .= "\n\n".$notes['tools'][$messageId];
        }

        return $content;
    }

    /**
     * The current turn of a buffered channel: the turn context, the legacy
     * BTEXT JSON envelope, and the images a vision model should see.
     *
     * @param array<string, mixed>                      $options
     * @param array{urls: list<string>, notice: string} $generatedImages
     *
     * @return string|array<int, array<string, mixed>>
     */
    private function bufferedCurrentTurn(Message $currentMessage, array $options, array $generatedImages, bool $includeImages): string|array
    {
        $fileText = is_string($options['attachment_text'] ?? null)
            ? $options['attachment_text']
            : ($currentMessage->getFileText() ?: '');
        $msgArr = [
            'BUNIXTIMES' => $currentMessage->getUnixTimestamp(),
            'BDATETIME' => $currentMessage->getDateTime(),
            'BFILEPATH' => $currentMessage->getFilePath() ?: '',
            'BFILETYPE' => $currentMessage->getFileType() ?: '',
            'BTOPIC' => $currentMessage->getTopic(),
            'BLANG' => $currentMessage->getLanguage(),
            'BTEXT' => $currentMessage->getText(),
            'BFILETEXT' => '' !== $fileText && FileAsData::isWanted($options) ? FileAsData::quote($fileText) : $fileText,
        ];

        // The provenance sentence has to go INTO the JSON body: the text part of
        // this turn is the encoded $msgArr, so appending after json_encode()
        // would hand the model a payload it can no longer parse.
        if ([] !== $generatedImages['urls'] && '' !== $generatedImages['notice']) {
            $msgArr['BTEXT'] .= "\n\n".$generatedImages['notice'];
        }

        // The turn context stays outside the envelope: BTEXT is what the
        // person wrote, and the block is data the system attached to it.
        $textContent = TurnContextBlock::prependTo(
            (string) json_encode($msgArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            self::turnContext($options),
        );

        $imageUrls = $includeImages ? $this->vision->imageDataUrls($currentMessage) : [];
        $imageUrls = array_merge($imageUrls, $generatedImages['urls']);
        if ([] !== $imageUrls) {
            $messageContent = $this->buildMultimodalContent($textContent, $imageUrls);

            $this->logger->info('ChatHandler: Images included for vision (non-streaming)', [
                'message_id' => $currentMessage->getId(),
                'image_count' => count($imageUrls),
            ]);
        } else {
            $messageContent = $textContent;
        }

        return $messageContent;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function turnContext(array $options): string
    {
        return is_string($options['turn_context'] ?? null) ? $options['turn_context'] : '';
    }
}
