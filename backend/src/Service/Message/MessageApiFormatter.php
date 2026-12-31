<?php

declare(strict_types=1);

namespace App\Service\Message;

use App\AI\Exception\ChatFailureReason;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Repository\SearchResultRepository;
use App\Service\Auth\ProviderDiagnosticsAccess;
use App\Service\Chat\Shared\SharedChats;
use App\Service\Chat\Stream\AnswerCutOff;
use App\Service\Chat\Stream\StreamMessageMeta;
use App\Service\Chat\StuckChatReaper;
use App\Service\File\DataUrlFixer;
use App\Service\Project\File\ProjectChatFullNotice;
use App\Service\Usage\TurnUsageRows;

/**
 * Serializes a persisted Message entity into the canonical API row shape.
 *
 * Single source of truth for issue #1070: the chat history endpoint
 * (GET /api/v1/chats/{id}/messages) and the single-message endpoint
 * (GET /api/v1/messages/{id}) must produce the exact same shape, because
 * the frontend reconciles the live SSE-streamed state against this
 * payload after `complete`. Keeping one formatter guarantees streaming
 * and reload can never diverge on files/media/metadata.
 */
final readonly class MessageApiFormatter
{
    /** The file sources of what the app made, as Files counts them under "AI created". */
    private const MADE_BY_THE_APP = ['generated', 'compute'];

    public function __construct(
        private SearchResultRepository $searchResultRepository,
        private DataUrlFixer $dataUrlFixer,
        private ProviderDiagnosticsAccess $diagnostics,
        private ?SharedChats $shared = null,
    ) {
    }

    /**
     * The rows of one chat. In a chat several people write in, each row says
     * who wrote it (`authorId`) or whose question it answers (`replyTo`).
     *
     * @param list<Message> $messages oldest first
     * @param int           $readerId who reads them, see {@see self::format()}
     *
     * @return list<array<string, mixed>>
     */
    public function formatMany(array $messages, int $readerId): array
    {
        $together = [] !== $messages && $this->severalWriteWith($messages[0]);

        return $this->rows($messages, $readerId, $together, withPeople: $together);
    }

    /**
     * One message, in the shape {@see self::formatMany()} gives it.
     *
     * @return array<string, mixed>
     */
    public function formatOne(Message $message, int $readerId): array
    {
        $together = $this->severalWriteWith($message);

        return $this->row($message, $readerId, $together, withPeople: $together);
    }

    private function severalWriteWith(Message $message): bool
    {
        return true === $this->shared?->countsId($message->getChatId());
    }

    /**
     * @param list<Message> $messages
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $messages, ?int $readerId, bool $together, bool $withPeople): array
    {
        $rows = [];
        foreach ($messages as $message) {
            if (!$message->isContinuationRequest()) {
                $rows[] = $this->row($message, $readerId, $together, $withPeople);
            }
        }

        return MessageTurnView::present($rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Message $message, ?int $readerId, bool $together, bool $withPeople): array
    {
        return PersonalThinking::row($readerId, $message, $together, $this->format($message, $readerId))
            + ($withPeople ? self::people($message) : []);
    }

    /**
     * @return array{authorId: ?int, replyTo: ?int, trackId: int, waiting: bool, unanswered: bool, stopped: bool, amongPeople: bool}
     */
    private static function people(Message $message): array
    {
        return [
            'authorId' => $message->authorId(),
            // An answer that does not name its person, like a spoken or an old one, is for the account it runs on.
            'replyTo' => 'IN' === $message->getDirection() ? null : Message::personOf($message),
            'trackId' => $message->getTrackingId(),
            'waiting' => Message::STATUS_WAITING === $message->getStatus(),
            'unanswered' => Message::STATUS_UNANSWERED === $message->getStatus(),
            'stopped' => 'cancelled' === $message->getStatus(),
            'amongPeople' => null !== $message->getMeta(MessageMeta::KEY_AMONG_PEOPLE),
        ];
    }

    /**
     * The rows of a publicly shared chat. Its reader is not told about the
     * owner's project, so no row says that the project is full, and not who
     * wrote in the chat or what an answer cost, nor what the AI thought where
     * several people write. An answer that is still being written is left out:
     * until its turn ends, its row holds nothing, or only what the AI said
     * before it started working. {@see self::isAnswering()} tells the reader
     * to come back for it.
     *
     * @param list<Message> $messages oldest first
     *
     * @return list<array<string, mixed>>
     */
    public function formatManyForPublicShare(array $messages): array
    {
        $finished = array_values(array_filter(
            $messages,
            static fn (Message $message): bool => !$message->isHidden()
                && ('OUT' !== $message->getDirection() || !self::isUnfinished($message)),
        ));

        return array_map(
            static fn (array $row): array => ['projectFull' => false, 'truncated' => false] + $row,
            $this->rows($finished, null, [] !== $finished && $this->severalWriteWith($finished[0]), withPeople: false),
        );
    }

    /**
     * Whether a turn the reader can see is still running: a question or an
     * answer that is not finished yet. Rows the reader does not see (another
     * version, an edited-away question, an inactive branch) do not count. A
     * turn left behind is settled after 30 minutes ({@see StuckChatReaper});
     * a chat run that asked its person a question stays open until they reply.
     *
     * @param list<Message> $messages
     */
    public static function isAnswering(array $messages): bool
    {
        foreach (self::visible($messages) as $message) {
            if (self::isUnfinished($message)) {
                return true;
            }
        }

        return false;
    }

    private static function isUnfinished(Message $message): bool
    {
        return \in_array($message->getStatus(), [...StuckChatReaper::MESSAGE_STATUSES, Message::STATUS_WAITING], true);
    }

    /**
     * The messages a reader sees, as entities: without hidden requests (the
     * one behind "Continue response"), superseded versions, edited-away
     * questions and inactive branches. Same rule as
     * {@see self::formatMany()}, for callers that need the text only.
     *
     * @param list<Message> $messages
     *
     * @return list<Message>
     */
    public static function visible(array $messages): array
    {
        return array_values(array_filter(
            $messages,
            static fn (Message $m): bool => !$m->isHidden() && !$m->isContinuationRequest() && MessageTurnView::isVisible([
                'versionSelected' => self::versionSelected($m),
                'editSelected' => self::editSelected($m),
                'branchInactive' => self::branchInactive($m),
            ]),
        ));
    }

    private static function versionSelected(Message $m): bool
    {
        return '0' !== (string) ($m->getMeta(MessageVersionService::VERSION_SELECTED) ?? '1');
    }

    private static function editSelected(Message $m): bool
    {
        return '0' !== (string) ($m->getMeta(MessageVersionService::EDIT_SELECTED) ?? '1');
    }

    private static function branchInactive(Message $m): bool
    {
        return '1' === (string) $m->getMeta(MessageVersionService::BRANCH_INACTIVE)
            || '1' === (string) $m->getMeta(MessageVersionService::AGAIN_QUESTION);
    }

    /**
     * The files of a message. `generated` is true for a file the app made (a
     * picture, a film, speech, a document, the output of a code run; the
     * sources Files counts as AI created): the chat marks its media as AI
     * generated. A person's own file that joined an answer is not marked.
     *
     * @return list<array{id: ?int, filename: string, fileType: string, filePath: string, fileSize: int, fileMime: string, generated: bool}>
     */
    private static function files(Message $m): array
    {
        $files = [];
        foreach ($m->getFiles() as $file) {
            $files[] = [
                'id' => $file->getId(),
                'filename' => $file->getFileName(),
                'fileType' => $file->getFileType(),
                'filePath' => $file->getFilePath(),
                'fileSize' => $file->getFileSize(),
                'fileMime' => $file->getFileMime(),
                'generated' => $file->isGenerated() || \in_array($file->getSource(), self::MADE_BY_THE_APP, true),
            ];
        }

        return $files;
    }

    /**
     * One row. Each person sees only what they used themselves, so the tokens
     * and costs of an answer are there for the person who asked for it, and
     * null for everybody else.
     *
     * @param int|null $readerId who reads it; null when nobody in particular does, as with a public link
     *
     * @return array<string, mixed>
     */
    public function format(Message $m, ?int $readerId): array
    {
        $filesData = self::files($m);

        // Get AI model metadata for assistant messages
        $aiModels = [];
        $webSearchData = null;
        $searchResultsData = [];
        $wasMultitask = false;
        $usage = null;
        $usageExtra = null;

        if ('OUT' === $m->getDirection()) {
            // Multi-task routing: the turn ran the DAG executor, so the
            // frontend shows the simple "Again" (full re-plan) control.
            $wasMultitask = '1' === $m->getMeta('multitask');

            // Chat model (used for generating the response)
            $chatProvider = $m->getMeta('ai_chat_provider');
            $chatModel = $m->getMeta('ai_chat_model');
            $chatModelIdMeta = $m->getMeta('ai_chat_model_id');
            if ($chatProvider || $chatModel) {
                $aiModels['chat'] = [
                    'provider' => $chatProvider,
                    'model' => $chatModel,
                    'model_id' => $chatModelIdMeta ? (int) $chatModelIdMeta : null,
                ];
            }

            // Sorting model (used for classification/routing)
            $sortingProvider = $m->getMeta('ai_sorting_provider');
            $sortingModel = $m->getMeta('ai_sorting_model');
            $sortingModelId = $m->getMeta('ai_sorting_model_id');
            if ($sortingProvider || $sortingModel) {
                $aiModels['sorting'] = [
                    'provider' => $sortingProvider,
                    'model' => $sortingModel,
                    'model_id' => $sortingModelId ? (int) $sortingModelId : null,
                ];
            }

            // Audio model (TTS pipeline used for voice reply, e.g. Piper).
            // Surfaced separately from `chat` so a page reload also shows
            // the actual TTS model under the "Audio Model" badge — see
            // issue #583.
            $audioProvider = $m->getMeta(MessageMeta::KEY_SPOKEN_BY);
            $audioModel = $m->getMeta('ai_audio_model');
            $audioModelId = $m->getMeta('ai_audio_model_id');
            if ($audioProvider || $audioModel) {
                $aiModels['audio'] = [
                    'provider' => $audioProvider,
                    'model' => $audioModel,
                    'model_id' => $audioModelId ? (int) $audioModelId : null,
                ];
            }

            // Live voice model that spoke this reply. Present even when the
            // live model answered itself and no chat model was involved.
            $voiceModel = $m->getMeta('voice_model_name') ?: $m->getMeta('voice_model');
            $voiceProvider = $m->getMeta('voice_provider');
            $voiceModelId = $m->getMeta('voice_model_id');
            if ($voiceProvider || $voiceModel) {
                $aiModels['voice'] = [
                    'provider' => $voiceProvider ?? '',
                    'model' => $voiceModel ?? '',
                    'model_id' => $voiceModelId ? (int) $voiceModelId : null,
                ];
            }

            // Usage taximeter: rebuild the per-message usage object from meta so
            // a page reload can reconstruct the session totals. Tokens live in
            // ai_chat_usage; the charged cost in ai_chat_cost (may be absent for
            // non-web channels); the model identity in ai_chat_provider/model.
            if (null !== $readerId && Message::personOf($m) === $readerId) {
                [$usage, $usageExtra] = [$this->buildUsage($m), $this->buildUsageExtra($m)];
            }

            // Web Search metadata
            $searchQuery = $m->getMeta('web_search_query');
            $searchResultsCount = $m->getMeta('web_search_results_count');
            if ($searchQuery || $searchResultsCount) {
                $webSearchData = [
                    'query' => $searchQuery,
                    'resultsCount' => $searchResultsCount ? (int) $searchResultsCount : 0,
                ];
                $pagesRead = (int) ($m->getMeta('web_search_pages_read') ?? 0);
                if ($pagesRead > 0) {
                    $webSearchData['pagesRead'] = $pagesRead;
                }

                // Load actual search results from DB.
                // Search results are stored on the INCOMING (user) message, but we need to display them
                // on the OUTGOING (AI) message.
                $incomingMessage = $this->searchResultRepository->findQuestionFor($m);

                if ($incomingMessage) {
                    $searchResults = $this->searchResultRepository->findByMessage($incomingMessage);
                    foreach ($searchResults as $sr) {
                        $searchResultsData[] = [
                            'title' => $sr->getTitle(),
                            'url' => $sr->getUrl(),
                            'description' => $sr->getDescription(),
                            'published' => $sr->getPublished(),
                            'source' => $sr->getSource(),
                            'thumbnail' => $sr->getThumbnail(),
                        ];
                    }
                }
            }
        } elseif ('IN' === $m->getDirection()) {
            // Check if web search was enabled for incoming message
            $webSearchEnabled = $m->getMeta(MessageMeta::KEY_WEB_SEARCH);
            if ('true' === $webSearchEnabled) {
                $webSearchData = [
                    'enabled' => true,
                ];
            }
        }

        // Fix data URL to file if needed (legacy migration)
        $filePath = $m->getFilePath();
        if ($m->getFile() && $filePath && str_starts_with($filePath, 'data:')) {
            $filePath = $this->dataUrlFixer->ensureFileOnDisk($m);
        }

        $originalTopic = $m->getMeta('original_topic');
        $originalMediaType = $m->getMeta('original_media_type');
        $split = StoredAdminDiagnostics::split((string) $m->getText());
        $errorFields = $this->buildErrorFields($m, $split['debug']);

        // Quoted reference the user attached when composing this message
        // ("Mention in chat"). Stored as message meta so it survives reload.
        $quotedText = $m->getMeta('quoted_text');
        $quotedMessageIdMeta = $m->getMeta('quoted_message_id');

        $mediaJob = $this->decodeMediaJobMeta($m);
        $text = $split['text'];
        if ('' === trim((string) $text) && null !== $mediaJob && 'running' === ($mediaJob['state'] ?? null)) {
            $text = match ($mediaJob['type'] ?? 'video') {
                'image' => '__IMAGE_GENERATING__',
                'audio' => '__AUDIO_GENERATING__',
                default => '__VIDEO_GENERATING__',
            };
        }

        return [
            'id' => $m->getId(),
            'text' => $text,
            'direction' => $m->getDirection(),
            'timestamp' => $m->getUnixTimestamp(),
            'provider' => $m->getProviderIndex(),
            'topic' => $m->getTopic(),
            'originalTopic' => $originalTopic,
            'originalMediaType' => $originalMediaType,
            'language' => $m->getLanguage(), 'thinking_seconds' => $this->thinkingSeconds($m),
            'createdAt' => $m->getDateTime(),
            'quotedText' => $quotedText,
            'quotedMessageId' => null !== $quotedMessageIdMeta ? (int) $quotedMessageIdMeta : null,
            'files' => $filesData, // Attached files (user uploads)
            'aiModels' => !empty($aiModels) ? $aiModels : null, // AI model metadata
            'webSearch' => $webSearchData, // Web search metadata
            'searchResults' => !empty($searchResultsData) ? $searchResultsData : null, // Actual search results
            'ragSources' => $this->decodeRagSources($m),
            'usage' => $usage, // Per-message token/cost usage (taximeter); null when absent or not the reader's
            'usageExtra' => $usageExtra, // Auxiliary usage of this turn (sorting/planning/transcription/media/TTS); null when absent
            'multitask' => $wasMultitask, // True when the turn ran the multi-task DAG
            // Per-node task-plan render state for reload (issue #1070 — DAG divergence).
            // Null for non-DAG turns, non-null only on OUT messages of DAG turns.
            'taskPlan' => $this->decodeTaskPlanMeta($m),
            // Background media job (Release 4.0 async video) — lets the UI show
            // a persistent "generating in background" banner after reload.
            'mediaJob' => $mediaJob,
            ...$errorFields,
            ...StreamMessageMeta::effortPayload($m),
            ...$this->notes($m),
            'agentId' => $this->agentIdFromMeta($m),
            'agentVersionId' => $this->intMeta($m, 'AGENTVERSIONID'),
            'versionGroup' => $this->intMeta($m, MessageVersionService::VERSION_GROUP),
            'versionIndex' => $this->intMeta($m, MessageVersionService::VERSION_INDEX),
            'versionSelected' => self::versionSelected($m),
            'editGroup' => $this->intMeta($m, MessageVersionService::EDIT_GROUP),
            'editIndex' => $this->intMeta($m, MessageVersionService::EDIT_INDEX),
            'editSelected' => self::editSelected($m),
            'branchInactive' => self::branchInactive($m),
            // Generated content (images, videos, audio from AI)
            'file' => ($m->getFile() && $filePath) ? [
                'path' => $filePath,
                'type' => $m->getFileType(),
            ] : null,
        ];
    }

    private function agentIdFromMeta(Message $m): ?int
    {
        return $this->intMeta($m, 'AGENTID');
    }

    /**
     * The sentences a message shows under itself.
     *
     * @return array{voiceReplyFailed: ?string, projectFull: bool, truncated: bool}
     */
    private function notes(Message $m): array
    {
        return [
            'voiceReplyFailed' => $this->voiceReplyFailedReason($m),
            'projectFull' => ProjectChatFullNotice::saidOn($m),
            'truncated' => AnswerCutOff::saidOn($m),
        ];
    }

    /**
     * Voice-reply failure reason stored when TTS was requested but no audio was
     * produced (#2282). Null when voice reply succeeded or was never requested.
     *
     * @return 'provider_error'|'empty_text'|'rate_limited'|null
     */
    private function voiceReplyFailedReason(Message $m): ?string
    {
        $raw = $m->getMeta('voice_reply_failed');
        if (!\is_string($raw) || '' === $raw) {
            return null;
        }

        return match ($raw) {
            'provider_error', 'empty_text', 'rate_limited' => $raw,
            default => null,
        };
    }

    private function intMeta(Message $m, string $key): ?int
    {
        $raw = $m->getMeta($key);
        if (null === $raw || !is_numeric($raw)) {
            return null;
        }
        $id = (int) $raw;

        return $id > 0 ? $id : null;
    }

    private function thinkingSeconds(Message $m): ?int
    {
        $raw = $m->getMeta('thinking_seconds');
        if (!is_string($raw) || !ctype_digit($raw)) {
            return null;
        }
        $seconds = (int) $raw;

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * Rebuild the per-message usage object for the taximeter from message meta.
     *
     * Shape mirrors the SSE `complete` `usage` payload:
     *   { promptTokens, completionTokens, totalTokens, cost, modelKey, kind, priceKnown }
     *
     * Returns null when no token usage was recorded (ai_chat_usage meta absent),
     * so the field is simply omitted rather than shipping a null-filled object.
     * `cost` is null when ai_chat_cost is absent (e.g. non-web channels that
     * never went through the taximeter write path).
     * `priceKnown` is false when the answer's model was imported without a
     * published price, so the cost line says "price unknown" instead of 0.00.
     *
     * @return array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string|null, modelKey: string, kind: string, priceKnown: bool}|null
     */
    private function buildUsage(Message $m): ?array
    {
        $raw = $m->getMeta('ai_chat_usage');
        if (null === $raw || '' === $raw) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $promptTokens = (int) ($decoded['prompt_tokens'] ?? 0);
        $completionTokens = (int) ($decoded['completion_tokens'] ?? 0);
        $totalTokens = (int) ($decoded['total_tokens'] ?? ($promptTokens + $completionTokens));

        $cost = $m->getMeta('ai_chat_cost');

        $provider = strtolower(trim((string) $m->getMeta('ai_chat_provider')));
        $model = trim((string) $m->getMeta('ai_chat_model'));
        if ('' !== $provider && '' !== $model) {
            $modelKey = $provider.':'.$model;
        } else {
            $modelKey = '' !== $model ? $model : ('' !== $provider ? $provider : 'unknown');
        }

        return [
            'promptTokens' => $promptTokens,
            'completionTokens' => $completionTokens,
            'totalTokens' => $totalTokens,
            'cost' => (null !== $cost && '' !== $cost) ? $cost : null,
            'modelKey' => $modelKey,
            'kind' => 'LLM',
            'priceKnown' => '0' !== (string) ($m->getMeta('ai_chat_price_known') ?? '1'),
        ];
    }

    /**
     * Decode the persisted `ai_usage_extra` meta (auxiliary usage of the turn:
     * sorting, planning, transcription, media renders, TTS) back into the API list shape.
     * Null when absent or malformed — the field is simply omitted.
     *
     * @return list<array{promptTokens: int, completionTokens: int, totalTokens: int, cost: string, modelKey: string, kind: string, priceKnown: bool}>|null
     */
    private function buildUsageExtra(Message $m): ?array
    {
        $entries = [];
        foreach (TurnUsageRows::all($m) as $entry) {
            $entries[] = [
                'promptTokens' => (int) ($entry['promptTokens'] ?? 0),
                'completionTokens' => (int) ($entry['completionTokens'] ?? 0),
                'totalTokens' => (int) ($entry['totalTokens'] ?? 0),
                'cost' => (string) ($entry['cost'] ?? '0'),
                'modelKey' => (string) ($entry['modelKey'] ?? 'unknown'),
                'kind' => (string) ($entry['kind'] ?? 'LLM'),
                'priceKnown' => !array_key_exists('priceKnown', $entry) || false !== $entry['priceKnown'],
            ];
        }

        return [] !== $entries ? $entries : null;
    }

    /**
     * Decode the persisted `task_plan` meta into the API shape expected by the
     * frontend mapper. Returns null for non-DAG messages or if the meta is absent.
     *
     * Shape: { reply_node: string, cards: list<{nodeId, capability, kind, state,
     *          text?, url?, type?, error?}> }
     *
     * @return array<string, mixed>|null
     */
    /**
     * @return list<array<string, mixed>>|null
     */
    private function decodeRagSources(Message $m): ?array
    {
        $raw = $m->getMeta('rag_sources');
        if (!is_string($raw) || '' === $raw) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || [] === $decoded) {
            return null;
        }

        return $decoded;
    }

    private function decodeTaskPlanMeta(Message $m): ?array
    {
        $raw = $m->getMeta('task_plan');
        if (null === $raw || '' === $raw) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['cards']) || !is_array($decoded['cards'])) {
            return null;
        }

        $maySeeDiagnostics = $this->diagnostics->viewerMaySee();
        $nodeDebug = $maySeeDiagnostics ? $this->nodeErrorDebug($m) : [];
        foreach ($decoded['cards'] as &$card) {
            if (!is_array($card)) {
                continue;
            }
            $storedCardDebug = isset($card['errorDebug']) && is_string($card['errorDebug']) && '' !== $card['errorDebug']
                ? $card['errorDebug']
                : null;
            unset($card['errorDebug']);
            if (isset($card['error']) && is_string($card['error'])) {
                $split = StoredAdminDiagnostics::split($card['error']);
                $card['error'] = $split['text'];
                if (null !== $split['debug']) {
                    $storedCardDebug = $split['debug'];
                }
            }
            if ($maySeeDiagnostics && null !== $storedCardDebug) {
                $card['errorDebug'] = $storedCardDebug;
            }
            $nodeId = $card['nodeId'] ?? null;
            if ($maySeeDiagnostics && is_string($nodeId) && isset($nodeDebug[$nodeId]) && '' !== $nodeDebug[$nodeId]) {
                $card['errorDebug'] = $nodeDebug[$nodeId];
            }
        }
        unset($card);

        return $decoded;
    }

    /**
     * Decode the persisted `media_job` meta into the API shape expected by the
     * frontend mapper. Returns null when no background job is attached.
     *
     * Shape: { job_id: string, type: string, state: string }
     *
     * @return array<string, mixed>|null
     */
    private function decodeMediaJobMeta(Message $m): ?array
    {
        $raw = $m->getMeta('media_job');
        if (null === $raw || '' === $raw) {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['job_id']) || !is_string($decoded['job_id'])) {
            return null;
        }

        unset($decoded['errorDebug'], $decoded['error_debug']);
        if (isset($decoded['error']) && is_string($decoded['error'])) {
            $decoded['error'] = StoredAdminDiagnostics::userText($decoded['error']);
        }

        return $decoded;
    }

    /**
     * @return array<string, string>
     */
    private function nodeErrorDebug(Message $m): array
    {
        $raw = $m->getMeta('node_error_debug');
        if (!is_string($raw) || '' === $raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $debug = [];
        foreach ($decoded as $nodeId => $value) {
            if (is_string($nodeId) && is_string($value) && '' !== $value) {
                $debug[$nodeId] = $value;
            }
        }

        return $debug;
    }

    /**
     * @return array{errorReason: ?string, canRetryModel: ?bool, errorDebug: ?string}
     */
    private function buildErrorFields(Message $m, ?string $embeddedDebug): array
    {
        if ('IN' === $m->getDirection()) {
            return [
                'errorReason' => null,
                'canRetryModel' => null,
                'errorDebug' => null,
            ];
        }

        $reasonRaw = $m->getMeta('error_reason') ?? $m->getMeta('error_type');
        $reason = is_string($reasonRaw) && '' !== $reasonRaw
            ? ChatFailureReason::tryFrom($reasonRaw)
            : null;

        if (null === $reason && 'ERROR' !== $m->getTopic() && null === $embeddedDebug) {
            return [
                'errorReason' => null,
                'canRetryModel' => null,
                'errorDebug' => null,
            ];
        }

        $resolved = $reason ?? ChatFailureReason::Unknown;
        $debug = null;
        // The account that hit the error is not an admin. An impersonating
        // administrator still receives the dump; the account's own session
        // does not, because the gate checks the signed token and the stash.
        if ($this->diagnostics->viewerMaySee()) {
            $stored = $m->getMeta('error_debug');
            $debug = is_string($stored) && '' !== $stored ? $stored : $embeddedDebug;
        }

        return [
            'errorReason' => $resolved->value,
            'canRetryModel' => $resolved->suggestsOtherModel(),
            'errorDebug' => is_string($debug) ? $debug : null,
        ];
    }
}
