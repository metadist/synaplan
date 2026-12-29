<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\AI\Service\AiFacade;
use App\Entity\File;
use App\Repository\ChatFileRepository;
use App\Service\File\ConversationFileCatalog;
use App\Service\Media\MediaGenerationService;
use App\Service\Media\MediaJob;
use App\Service\Media\TtsTextSanitizer;
use App\Service\Message\Handler\Media\MediaGenerationRun;
use App\Service\Message\Handler\Media\MediaJobDetach;
use App\Service\Message\Handler\Media\MediaModelResolver;
use App\Service\Message\Handler\Media\MediaPrompt;
use App\Service\Message\Handler\Media\MediaReferences;
use App\Service\Message\Handler\Media\MediaRefusal;
use App\Service\Message\Handler\Media\MediaRequestGuard;
use App\Service\Message\Handler\Media\MediaTurnBudget;
use App\Service\Message\Handler\Media\MediaTurnRequest;

/**
 * Starts one picture, film or speech for a run on the classic media path:
 * the same model choice, the same checks of the account's limits and
 * budget, and the same background job. The run does not wait here; the
 * job's file joins the run's message when it is done, and the run waits
 * for it only when it needs the file ({@see ChatRunMediaWait}).
 */
final readonly class ChatRunMediaStart
{
    /** What the classic media path takes per prompt, and what one speech file speaks before it is cut. */
    public const MAX_CHARS = MediaGenerationService::MAX_PROMPT_CHARS;
    public const MAX_SPEECH_CHARS = TtsTextSanitizer::MAX_SYNTHESIS_CHARS;

    public const NO_PROMPT = 'Describe what to make in "prompt". Nothing was started.';
    public const NO_TEXT = 'Pass the words to speak in "text". Nothing was started.';
    public const TOO_LONG = 'The text is too long for one call. Split it into several. Nothing was started.';
    public const SPEECH_TOO_LONG = 'One speech file speaks up to %d characters; the rest would be cut off. Call create_speech once per part, in order. Nothing was started.';
    public const NOT_A_PICTURE = 'file_id %d is not a picture of this chat. Pass pictures the chat holds or this run made. Nothing was started.';
    public const NO_BACKGROUND_FILM = 'The film model set up here cannot make a film in the background, so a run cannot make one. Tell the person; the admin can choose another film model under Models.';
    public const NOT_HERE = 'Media cannot be made in this chat. Nothing was started.';
    public const SHARED_LIMIT = 'A usage limit is reached, so it cannot be made now.';
    public const NOT_STARTED = 'It could not be started. Tell the person; nothing was charged.';

    private const TOPICS = [MediaJob::TYPE_IMAGE => 'tools:pic', MediaJob::TYPE_VIDEO => 'tools:vid', MediaJob::TYPE_AUDIO => 'tools:tts'];
    private const ASPECTS = ['16:9', '9:16', '1:1'];
    /** The picture formats the tool offers; the image model renders the nearest one it supports. */
    public const IMAGE_ASPECTS = ['1:1', '3:4', '4:3', '2:3', '3:2', '9:16', '16:9'];
    private const WORDS = [MediaJob::TYPE_IMAGE => 'a picture', MediaJob::TYPE_VIDEO => 'a film', MediaJob::TYPE_AUDIO => 'speech'];
    private const TAKES = [MediaJob::TYPE_IMAGE => 'usually under a minute', MediaJob::TYPE_VIDEO => 'usually a few minutes', MediaJob::TYPE_AUDIO => 'usually under a minute'];

    public function __construct(
        private ChatRunReplyFiles $reply,
        private ChatFileRepository $files,
        private ConversationFileCatalog $catalog,
        private MediaModelResolver $models,
        private MediaRequestGuard $guard,
        private MediaTurnBudget $budget,
        private MediaGenerationRun $media,
        private ChatRunMediaRoom $room,
        private AiFacade $ai,
    ) {
    }

    /** @param array<string, mixed> $args */
    public function start(ChatRunScope $scope, ChatRunState $state, string $kind, array $args): ChatToolResult
    {
        $text = trim(\is_string($args[MediaJob::TYPE_AUDIO === $kind ? 'text' : 'prompt'] ?? null) ? $args[MediaJob::TYPE_AUDIO === $kind ? 'text' : 'prompt'] : '');
        if ('' === $text) {
            return ChatToolResult::failed(MediaJob::TYPE_AUDIO === $kind ? self::NO_TEXT : self::NO_PROMPT);
        }
        if (mb_strlen($text) > self::MAX_CHARS) {
            return ChatToolResult::failed(self::TOO_LONG);
        }
        if (MediaJob::TYPE_AUDIO === $kind && mb_strlen(TtsTextSanitizer::sanitize($text)) > self::MAX_SPEECH_CHARS) {
            return ChatToolResult::failed(sprintf(self::SPEECH_TOO_LONG, self::MAX_SPEECH_CHARS));
        }
        $sources = $this->sources($scope, $kind, $args);
        if (\is_int($sources)) {
            return ChatToolResult::failed(sprintf(self::NOT_A_PICTURE, $sources));
        }
        if (!$this->room->free($scope->user, $kind)) {
            // The account runs as many jobs as it may, or as its plan has left: the call runs again once one ends.
            return ChatToolResult::waitsForMedia();
        }
        $message = $this->reply->incoming($state);
        // An incognito run has no message: its file stays ephemeral and joins the session.
        $shownOn = null !== $state->incognito ? 0 : $state->replyMessageId ?? $state->incomingMessageId;
        if (null === $message || null === $shownOn) {
            return ChatToolResult::failed(self::NOT_HERE);
        }

        $classification = ['topic' => self::TOPICS[$kind], 'language' => self::language($args, $message->getLanguage(), $state->locale)];
        if (MediaJob::TYPE_VIDEO === $kind && \is_int($args['seconds'] ?? null) && $args['seconds'] > 0) {
            $classification['duration'] = $args['seconds'];
        }
        $options = [MediaJob::OPT_CHAT_RUN => ['run' => $state->runId, 'message' => $shownOn, 'incognito' => null !== $state->incognito]];
        $aspects = match ($kind) {
            MediaJob::TYPE_VIDEO => self::ASPECTS,
            MediaJob::TYPE_IMAGE => self::IMAGE_ASPECTS,
            default => [],
        };
        if (\in_array($args['aspect_ratio'] ?? null, $aspects, true)) {
            $options['aspect_ratio'] = $args['aspect_ratio'];
        }
        $references = new MediaReferences($sources, [], null);
        $choice = $this->models->choose($message, $classification, new MediaPrompt($text, $kind, $references));
        if (null === $choice) {
            return ChatToolResult::failed(self::NOT_STARTED);
        }
        $request = new MediaTurnRequest($message, [], $classification, $options, $text, $choice->mediaType, $choice->references, $this->models->resolve($message, $choice), $this->models->effectiveUserId($message));
        if ($request->effectiveUserId !== $state->userId) {
            return ChatToolResult::failed(self::NOT_HERE);
        }
        // No model is set up, or the account's limit or budget is reached: say it as the classic chat does.
        $refusal = $this->guard->refusal($request);
        if (null === $refusal && null !== $refusal = $this->budget->refusal($request, $this->budget->user($message))) {
            // In a chat several people write in the others read it too, and how much the person has left is not for them.
            $refusal = $scope->shared ? new MediaRefusal(self::SHARED_LIMIT, []) : $refusal;
        }
        if (null !== $refusal) {
            return ChatToolResult::failed($refusal->text.' Nothing was started.');
        }
        if (MediaJob::TYPE_VIDEO === $kind && !$this->ai->supportsAsyncVideo((string) $request->model->provider)) {
            return ChatToolResult::failed(self::NO_BACKGROUND_FILM);
        }

        $result = $this->media->execute($request, $this->budget->user($message), static function (): void {}, null);
        $job = \is_array($result['metadata']['media_job'] ?? null) ? $result['metadata']['media_job'] : [];
        if (!\is_string($job['job_id'] ?? null) || 'running' !== ($job['state'] ?? null)) {
            if (true === ($result['metadata'][MediaJobDetach::AT_CEILING] ?? false)) {
                // Another turn of the account took the last room in between: wait for it like any full account.
                return ChatToolResult::waitsForMedia();
            }

            return ChatToolResult::failed(\is_string($result['text'] ?? null) && '' !== trim($result['text']) ? trim($result['text']).' Nothing was started.' : self::NOT_STARTED);
        }

        $label = ChatRunMediaBook::label($text);
        $state->media[] = ['job' => $job['job_id'], 'kind' => $kind, 'label' => $label];
        $name = ChatRunMediaBook::name(\count($state->media) - 1);

        return ChatToolResult::text(sprintf(
            'Started %s in the background as %s ("%s"); it takes %s. It is attached to your answer by itself; do not say where it shows. '
            .'Keep working on the other parts of the task meanwhile. When you need the file itself (to send, share, save or describe it), call wait_for_media; it gives you the file_id.',
            self::WORDS[$kind],
            $name,
            $label,
            self::TAKES[$kind],
        ))->named($label, 'media');
    }

    /**
     * The pictures a call starts from, as paths on disk; the ID of the first
     * one that is not a picture of this chat instead.
     *
     * @param array<string, mixed> $args
     *
     * @return list<string>|int
     */
    private function sources(ChatRunScope $scope, string $kind, array $args): array|int
    {
        $ids = match ($kind) {
            MediaJob::TYPE_IMAGE => \is_array($args['file_ids'] ?? null) ? $args['file_ids'] : [],
            MediaJob::TYPE_VIDEO => isset($args['file_id']) ? [$args['file_id']] : [],
            default => [],
        };
        $paths = [];
        foreach (array_values(array_unique($ids, \SORT_REGULAR)) as $raw) {
            $id = is_numeric($raw) ? (int) $raw : 0;
            $file = $id > 0 ? $scope->file($this->files, $id) : null;
            $path = $file instanceof File && str_starts_with(strtolower($file->getFileMime()), 'image/') ? $this->catalog->absolutePath($file) : null;
            if (null === $path) {
                return $id;
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /** @param array<string, mixed> $args */
    private static function language(array $args, ?string $messageLanguage, string $locale): string
    {
        foreach ([$args['language'] ?? null, $messageLanguage, $locale] as $candidate) {
            if (\is_string($candidate) && 1 === preg_match('/^[a-z]{2}$/', strtolower(trim($candidate)))) {
                return strtolower(trim($candidate));
            }
        }

        return 'en';
    }
}
