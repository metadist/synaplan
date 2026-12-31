<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Service\Chat\Loop\ChatLoopGate;
use App\Service\Chat\Loop\ChatLoopTurn;
use App\Service\Chat\Loop\ChatRunMessageAnswer;
use App\Service\Chat\Loop\ChatRunQuestions;
use App\Service\Chat\Shared\SharedChatTurns;
use App\Service\Message\MessageForwardingService;
use App\Service\Message\Processing\TurnHistoryLoader;
use App\Service\Message\TypedAddresses;
use App\Service\Project\File\ProjectChatFullNotice;
use App\Service\Project\File\ProjectFileIntake;
use App\Service\Project\Item\ProjectZone;
use App\Service\Project\ProjectChatScope;
use App\Service\Project\ProjectTurnContext;
use App\Service\Realtime\SseWriter;
use App\Service\Widget\WidgetKnowledgeFolder;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sets a streamed turn up before the model runs: the chat, the answer to
 * continue, the quoted source, the incoming message with its files, and the
 * processing options for the message pipeline. In a chat several people
 * write in, a message may have to wait for its turn, or may not be for the AI
 * at all ({@see SharedChatTurns}).
 *
 * An incognito turn stays in memory: no chat is loaded and the incoming
 * message is never persisted, so every write below is guarded.
 */
final readonly class StreamTurnPreparer
{
    /**
     * What a continuation asks the model, in place of a question: the end of
     * the answer and the request to go on from there, which is how the model's
     * maker says to resume an interrupted response. Asked only to "continue",
     * a model replied about the answer; asked to repeat its last words first,
     * it refused.
     */
    private const CONTINUATION_REQUEST = 'Your previous response was cut off at the output limit%s. '
        .'Continue from where you left off: write only the text that comes next, starting at the exact point where it stopped. '
        .'Add no introduction, no apology and no comment, and do not repeat what is already written.';

    private const TOO_FAST = 'Too many messages at once';
    private const NO_ACCESS = 'Chat not found or access denied';

    /** "Continue" writes on in an answer of the chat. Waiting would not help: by then the chat has gone on. */
    private const CANNOT_CONTINUE_NOW = 'Another answer is being written in this chat';

    public function __construct(
        private EntityManagerInterface $em,
        private MessageForwardingService $messageForwardingService,
        private StreamMessageMeta $meta,
        private LoggerInterface $logger,
        private ProjectChatScope $projects,
        private StreamAttachmentGate $attachments,
        private ProjectFileIntake $projectFiles,
        private ChatRunMessageAnswer $messageAnswers,
        private StreamGuestTrial $guestTrial,
        private SharedChatTurns $turns,
    ) {
    }

    /**
     * Whether the turn may write into the chat it names, and may start now.
     * Asked before anything else of it happens: a turn that may not must not
     * become the running answer of somebody else's chat.
     *
     * @return bool false when it may not, or has to wait; the client already got the event that says so
     */
    public function admit(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): bool
    {
        if (!$turn->incognito) {
            $chat = $this->em->getRepository(Chat::class)->find((int) $turn->chatId);
            if (!$chat || !$this->turns->mayWrite($turn->caller, $chat)) {
                $sse->send('error', ['error' => self::NO_ACCESS]);

                return false;
            }
            $state->chat = $chat;
        }

        // A guest and a widget visitor may only write into the chat of their own session.
        if (!$turn->caller->mayWriteInto((int) $turn->chatId)) {
            $sse->send('error', ['error' => $turn->caller->isGuest() ? 'Chat does not belong to this guest session' : 'Chat does not belong to this widget session']);

            return false;
        }

        return null === $state->chat || !$this->turns->takesTurns($turn, $state->chat) || $this->isNext($sse, $turn, $state, $state->chat);
    }

    /**
     * What a person says to the others in the chat asks no model, so somebody
     * over a limit may still say it.
     *
     * @return bool false when the message is for the AI, and nothing happened yet; else the client got its last event
     */
    public function storesTalk(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): bool
    {
        $chat = $turn->incognito ? null : $this->em->getRepository(Chat::class)->find((int) $turn->chatId);
        if (!$chat instanceof Chat || !$this->turns->mayWrite($turn->caller, $chat) || !$this->turns->takesTurns($turn, $chat)) {
            return false;
        }
        $state->chat = $chat;

        return $this->mayWriteOnceLocked($turn, $state, $chat) && $this->isStoredAsTalk($sse, $turn, $state, $chat);
    }

    /**
     * Where several people write, one answer comes after the other. A message
     * that comes too early is stored and seen like any other; a worker
     * answers it when its turn comes. The chat stays locked until this turn
     * has its message stored, so of two people who write in the same moment
     * one is first.
     */
    private function isNext(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state, Chat $chat): bool
    {
        if (!$this->mayWriteOnceLocked($turn, $state, $chat)) {
            $sse->send('error', ['error' => self::NO_ACCESS]);

            return false;
        }
        if (null !== $turn->input->waitingMessageId) {
            $state->incoming = $this->turns->claim($turn->input->waitingMessageId, $chat);

            return null !== $state->incoming;
        }
        if ($this->isStoredAsTalk($sse, $turn, $state, $chat)) {
            return false;
        }
        if ($this->turns->isFree($chat)) {
            $this->turns->closeBrokenOff($chat);

            return true;
        }
        if ($turn->input->continueMessageId) {
            $sse->send('error', ['error' => self::CANNOT_CONTINUE_NOW, 'trackId' => $turn->trackId]);

            return false;
        }

        $this->createIncoming($turn, $state, Message::STATUS_WAITING);
        if ($this->attachFiles($sse, $turn, $state)) {
            $message = $state->incoming();
            $this->turns->wait($message, $turn);
            $sse->send('message_waiting', ['messageId' => $message->getId(), 'chatId' => $message->getChatId(), 'trackId' => $turn->trackId]);
        }

        return false;
    }

    /** Getting the lock can take a while, so the right to write is asked once more behind it. */
    private function mayWriteOnceLocked(StreamTurnRequest $turn, StreamTurnState $state, Chat $chat): bool
    {
        $state->unlock = $this->turns->lock($chat);

        return $this->turns->mayWrite($turn->caller, $chat);
    }

    /**
     * A message for the others is stored and shown, and that is all of it.
     * Said again in other words, it stays the message it was: a second one
     * would hide what its author said since.
     *
     * @return bool false when the message is for the AI, and nothing happened yet; else the client got its last event
     */
    private function isStoredAsTalk(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state, Chat $chat): bool
    {
        $state->quotedMessageId = $this->provenQuoteSource($turn, $state);
        if (!$this->turns->isTalk($turn, $chat, $state->quotedMessageId)) {
            return false;
        }
        if ($this->turns->talkComesTooFast($turn)) {
            $sse->send('error', ['error' => self::TOO_FAST, 'code' => 'server_busy', 'trackId' => $turn->trackId]);

            return true;
        }
        $reworded = $this->turns->reworded($turn, $chat);
        if (null === $reworded) {
            $this->createIncoming($turn, $state, 'complete');
        } else {
            $state->incoming = $reworded->setText($state->messageText);
            TypedAddresses::vouch($reworded);
            $this->em->flush();
        }
        if ($this->attachFiles($sse, $turn, $state)) {
            $message = $state->incoming();
            $this->turns->keepTalk($message, null !== $reworded);
            $sse->send('message_stored', ['messageId' => $message->getId(), 'chatId' => $message->getChatId(), 'trackId' => $turn->trackId]);
        }

        return true;
    }

    /**
     * Sets up a turn that was admitted ({@see admit()}).
     *
     * @return bool false when the turn cannot start; the client already got the error event
     */
    public function prepare(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): bool
    {
        if (!$this->loadContinued($sse, $turn, $state)) {
            return false;
        }

        $state->quotedMessageId = $this->provenQuoteSource($turn, $state);
        $this->answerOpenQuestions($turn, $state);
        $isNew = null === $state->incoming;
        if ($isNew) {
            $this->createIncoming($turn, $state);
        }

        // #1024: the operator's prompt goes to WhatsApp before the answer, so
        // the whole exchange shows there. Not for widget or guest callers, the
        // synthetic continuation, an "Again" (same prompt twice) or incognito
        // (no chat).
        $caller = $turn->caller;
        if (!$caller->isWidget() && !$caller->isGuest() && !$turn->input->continueMessageId && !$turn->options->isAgain() && null !== $state->chat) {
            $this->messageForwardingService->forwardUserPromptIfNeeded($state->chat, $state->messageText);
        }

        // The turn is accepted: a guest pays for it now, however it ends.
        if (!$this->attachFiles($sse, $turn, $state) || !$this->guestTrial->spend($sse, $turn, $state)) {
            return false;
        }
        if ($isNew && null !== $state->unlock && null === $state->continued) {
            $this->turns->announce($state->incoming());
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function processingOptions(StreamTurnRequest $turn, StreamTurnState $state): array
    {
        $options = $turn->options;
        $continues = (bool) $turn->input->continueMessageId;
        $processingOptions = [
            // The rest of a cut-off answer is written without thinking: a
            // thinking block would land in the middle of the answer.
            'reasoning' => $options->reasoning && !$continues,
            ...('' !== $options->reasoningEffort && !$continues ? ['reasoning_effort' => $options->reasoningEffort] : []),
            'web_search' => $options->webSearch,
            'voice_reply' => $options->voiceReply,
            TurnHistoryLoader::IS_CONTINUATION => $continues,
            ...(null !== $state->continued ? [TurnHistoryLoader::CONTINUED_TOPIC => $state->continued->getTopic()] : []),
            ...(null !== $options->again?->replaces ? [TurnHistoryLoader::AGAIN_OF => $options->again->replaces] : []),
            'perf_timer' => $state->perfTimer,
            // #881: the memory job is dispatched after the reply is stored;
            // ChatHandler hands it back in `metadata.extraction_payload`.
            'defer_memory_extraction' => true,
            'client_country' => $turn->caller->clientCountry,
            // Lets a long media render be cancelled from another worker.
            'track_id' => (string) $turn->trackId,
            // A worker does not sit and watch a run that goes on in the background.
            ...(null !== $turn->input->waitingMessageId ? [ChatLoopTurn::UNFOLLOWED => true] : []),
            // #1146: the media handler bills a render the moment the provider
            // does, so a disconnect cannot skip it (`usage_recorded`).
            'record_media_usage' => true,
        ];

        if (null !== $options->agent) {
            $processingOptions['agentId'] = $options->agent->agentId;
            if ($options->agent->draft) {
                $processingOptions['agentDraft'] = true;
            }
            if (null !== $options->agent->versionId) {
                $processingOptions['agentVersionId'] = $options->agent->versionId;
            }
        }

        $quote = $turn->input->quote;
        if (null !== $quote) {
            $processingOptions['quoted_text'] = $quote->text;
            if (null !== $state->quotedMessageId) {
                $processingOptions['quoted_message_id'] = $state->quotedMessageId;
            }
        }

        if (!$turn->caller->isWidget() && !$turn->caller->isGuest()) {
            $processingOptions['capture_transcript'] = true;
        }

        if ($turn->caller->isGuest()) {
            $processingOptions['is_guest_mode'] = true;
        }

        if ($turn->caller->isWidget() || $turn->caller->isGuest() || $options->savedContext->disableMemories) {
            $processingOptions['disable_memories'] = true;
        }
        if ($options->savedContext->disableKnowledge) {
            $processingOptions['disable_knowledge'] = true;
        }

        if (null !== $state->answeredQuestions) {
            $processingOptions[ChatRunQuestions::TURN_OPTION] = $state->answeredQuestions;
        }

        if ($turn->incognito) {
            // Persistence is guarded throughout the pipeline while memory,
            // knowledge and feedback reads stay on — not `disable_memories`.
            // Media stays inline so it can be tracked as ephemeral.
            $processingOptions['incognito'] = true;
            $processingOptions['incognito_history'] = $turn->incognitoHistory;
            $processingOptions['force_inline_media'] = true;
            if (null !== $turn->incognitoSession) {
                // The tab's session lets the turn run on the loop; without it the turn takes today's path.
                $processingOptions[ChatLoopGate::INCOGNITO_SESSION] = $turn->incognitoSession;
            }
        }

        return $this->withProject($this->withModelAndPrompt($processingOptions, $turn), $turn, $state);
    }

    /**
     * A message written while a run of this chat waits with its questions
     * answers them: that run ends, and this turn knows what was asked. The
     * caller may write in the chat (see {@see admit()}), and only a run they
     * started is closed; in incognito, only a run of their own session. A
     * failure here never keeps the message from its turn.
     */
    private function answerOpenQuestions(StreamTurnRequest $turn, StreamTurnState $state): void
    {
        $caller = $turn->caller;
        $incognito = $turn->incognito ? $turn->incognitoSession : null;
        if ((null === $state->chat && null === $incognito) || $caller->isWidget() || $caller->isGuest() || $turn->input->continueMessageId) {
            return;
        }
        try {
            $state->answeredQuestions = null !== $incognito
                ? $this->messageAnswers->takeIncognito($incognito, (int) $caller->user->getId())
                : $this->messageAnswers->take((int) $state->chat->getId(), (int) $caller->user->getId());
        } catch (\Throwable $e) {
            $this->logger->warning('The open questions of a chat run were not closed by the new message', ['chat_id' => $state->chat?->getId(), 'exception' => $e]);
        }
    }

    private function loadContinued(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): bool
    {
        $continueMessageId = $turn->input->continueMessageId;
        if (!$continueMessageId) {
            return true;
        }

        $original = $this->em->getRepository(Message::class)->find((int) $continueMessageId);
        if (!$original || !AnswerCutOff::mayBeContinuedBy($original, $turn->caller->user->getId(), (int) $turn->chatId)) {
            $sse->send('error', ['error' => 'Original message not found']);

            return false;
        }

        $seam = new ContinuationSeam($original->getText());
        $end = $seam->end();
        $state->continued = $original;
        $state->seam = $seam;
        $state->messageText = sprintf(self::CONTINUATION_REQUEST, '' === $end ? '' : ' and ended with `'.$end.'`');

        return true;
    }

    /**
     * The quoted source counts only when it belongs to the same chat and
     * its account; otherwise just the quoted text is used.
     */
    private function provenQuoteSource(StreamTurnRequest $turn, StreamTurnState $state): ?int
    {
        $quote = $turn->input->quote;
        if (null === $quote || null === $quote->messageId) {
            return null;
        }

        $source = $this->em->getRepository(Message::class)->find($quote->messageId);
        if ($source
            && $source->getUserId() === ($state->chat?->getUserId() ?? $turn->caller->user->getId())
            && $source->getChatId() === (int) $turn->chatId
        ) {
            return $quote->messageId;
        }

        return null;
    }

    private function createIncoming(StreamTurnRequest $turn, StreamTurnState $state, string $status = 'processing'): void
    {
        $continued = (bool) $turn->input->continueMessageId;

        $incoming = new Message();
        $incoming->setUserId($state->chat?->getUserId() ?? (int) $turn->caller->user->getId());
        $incoming->setAuthorId($turn->caller->personId());
        $incoming->setChat($state->chat);
        $incoming->setTrackingId((int) $turn->trackId);
        $incoming->setProviderIndex('WEB');
        $incoming->setUnixTimestamp(time());
        $incoming->setDateTime(date('YmdHis'));
        $incoming->setMessageType('WEB');
        $incoming->setFile(0);
        $incoming->setTopic($continued ? Message::CONTINUE_TOPIC : 'CHAT');
        $incoming->setLanguage($state->continued ? $state->continued->getLanguage() : $turn->caller->uiLanguage);
        $incoming->setText($state->messageText);
        $incoming->setDirection('IN');
        $incoming->setStatus($continued ? Message::STATUS_HIDDEN : $status);
        // Asked again, the question before still stands for its addresses, when it was typed.
        if (!$continued && null === $turn->options->again) {
            TypedAddresses::vouch($incoming);
        }
        $state->incoming = $incoming;

        // Incognito keeps the message transient: no id, and every setMeta()
        // and addFile() below stays in memory.
        if (!$turn->incognito) {
            $this->em->persist($incoming);
            $this->em->flush();
        }

        // The quote survives a reload as a blockquote in the person's bubble;
        // flushed before the file reload below detaches everything.
        $quote = $turn->input->quote;
        if (null !== $quote) {
            $incoming->setMeta('quoted_text', $quote->text);
            if (null !== $state->quotedMessageId) {
                $incoming->setMeta('quoted_message_id', (string) $state->quotedMessageId);
            }
            if (!$turn->incognito) {
                $this->em->flush();
            }
        }

        // Stored before the model runs, so a question whose answer failed or
        // was stopped is asked again with the web search it was asked with.
        if ($turn->options->webSearch) {
            $incoming->setMeta(MessageMeta::KEY_WEB_SEARCH, 'true');
            if (!$turn->incognito) {
                $this->em->flush();
            }
        }

        // A project chat reads times for the board after the answer, in a
        // job that has no request: the zone of the screen stays with the message.
        $zone = $turn->caller->clientTimezone;
        if (null !== $zone && !$turn->incognito && null !== $state->chat?->getProjectId() && !$turn->caller->isWidget() && !$turn->caller->isGuest()) {
            $incoming->setMeta(ProjectZone::TURN_META, $zone);
            $this->em->flush();
        }

        $agent = $turn->options->agent;
        $this->meta->stampAgentId($incoming, $agent?->agentId, $agent?->versionId);
        if (null !== $agent && !$turn->incognito) {
            $this->em->flush();
        }
    }

    /**
     * Files of any status (uploaded, extracted, vectorized) the caller may
     * attach: a person's own, a widget visitor's session uploads, a guest's
     * only from the chat of their session.
     * A persisted message is flushed and reloaded so its file collection is
     * fresh — refresh() is not reliable for collections.
     */
    private function attachFiles(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): bool
    {
        $incoming = $state->incoming();
        $fileCount = 0;
        foreach ($turn->input->fileIds as $fileId) {
            $file = $this->em->getRepository(File::class)->find($fileId);
            if (!$file || !$this->attachments->allows($turn->caller, $file)) {
                $this->logger->warning('Stream: file id is not available to the caller, not attached', [
                    'file_id' => $fileId,
                    'guest' => $turn->caller->isGuest(),
                    'widget' => $turn->caller->isWidget(),
                ]);
                continue;
            }

            $incoming->addFile($file);
            $file->keepAfterChatSend($turn->incognito);
            ++$fileCount;

            $this->logger->info('StreamController: File attached to message', [
                'message_id' => $incoming->getId(),
                'file_id' => $fileId,
                'file_path' => $file->getFilePath(),
                'file_type' => $file->getFileType(),
                'file_status' => $file->getStatus(),
            ]);
        }

        if (0 === $fileCount) {
            return true;
        }

        // Legacy file flag.
        $incoming->setFile($fileCount);
        if (!$turn->incognito && !$this->reloadWithFiles($sse, $turn, $state)) {
            return false;
        }
        if (!$turn->incognito) {
            foreach ($state->incoming()->getFiles() as $attached) {
                $this->projectFiles->attached($attached, $state->chat, $state->incoming());
            }
            ProjectChatFullNotice::announce($sse, $state->incoming());
        }

        $this->logger->info('StreamController: Files attached and entity reloaded', [
            'message_id' => $state->incoming()->getId(),
            'files_count' => $state->incoming()->getFiles()->count(),
        ]);

        $sse->send('status', [
            'message' => "Processing $fileCount file(s)...",
            'stage' => 'preprocessing',
            'file_count' => $fileCount,
        ]);

        return true;
    }

    private function reloadWithFiles(SseWriter $sse, StreamTurnRequest $turn, StreamTurnState $state): bool
    {
        $this->em->flush();

        $messageId = $state->incoming()->getId();
        $state->chatId = $state->incoming()->getChatId();

        $this->em->clear();

        $state->incoming = $this->em->getRepository(Message::class)->find($messageId);
        if (!$state->incoming) {
            $this->logger->error('StreamController: Message not found after refresh!', [
                'message_id' => $messageId,
            ]);
            $sse->send('error', ['message' => 'Internal error: Message lost']);

            return false;
        }

        // A reloaded chat avoids a cascade-persist error.
        if ($state->chatId) {
            $state->chat = $this->em->getRepository(Chat::class)->find($state->chatId);
            if ($state->chat) {
                $state->incoming->setChat($state->chat);
            }
        }

        // The answer to continue has to stay managed too.
        if ($state->continued) {
            $state->continued = $this->em->getRepository(Message::class)->find((int) $turn->input->continueMessageId);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $processingOptions
     *
     * @return array<string, mixed>
     */
    private function withModelAndPrompt(array $processingOptions, StreamTurnRequest $turn): array
    {
        $options = $turn->options;
        if ($options->modelId) {
            if ($options->isAgain()) {
                $processingOptions['model_id'] = (int) $options->modelId;
                $processingOptions['is_again'] = true;
            } else {
                $processingOptions['override_model_id'] = (int) $options->modelId;
            }
            $this->logger->info('StreamController: Model specified', [
                'model_id' => $options->modelId,
                'is_again' => $options->isAgain(),
            ]);
        }

        $isWidget = $turn->caller->isWidget();
        $fixedTaskPrompt = $options->fixedTaskPromptTopic;
        if ($isWidget) {
            // A widget answers with its own task prompt; no sorting.
            $processingOptions['is_widget_mode'] = true;
            if ($fixedTaskPrompt) {
                $processingOptions['fixed_task_prompt'] = $fixedTaskPrompt;
                $this->logger->info('StreamController: Using fixed task prompt for widget', [
                    'task_prompt' => $fixedTaskPrompt,
                ]);
            }
        } elseif ($fixedTaskPrompt) {
            $processingOptions['fixed_task_prompt'] = $fixedTaskPrompt;
            $this->logger->info('StreamController: Using API-selected task prompt', [
                'task_prompt' => $fixedTaskPrompt,
            ]);
        }

        return $this->withRagGroupKey($processingOptions, $turn->caller, $options->ragGroupKey);
    }

    /**
     * The knowledge-base folder picked in the composer. A widget never
     * honours a caller-supplied key: it searches its own folder, as on the
     * widget's message route, so an embedding page cannot widen or redirect
     * retrieval.
     *
     * @param array<string, mixed> $processingOptions
     *
     * @return array<string, mixed>
     */
    private function withRagGroupKey(array $processingOptions, StreamCaller $caller, ?string $ragGroupKey): array
    {
        if (null !== $caller->widgetSession) {
            $processingOptions['rag_group_key'] = WidgetKnowledgeFolder::key($caller->widgetSession->getWidgetId());

            return $processingOptions;
        }
        if (empty($ragGroupKey)) {
            return $processingOptions;
        }

        $processingOptions['rag_group_key'] = $ragGroupKey;
        $this->logger->info('StreamController: Scoping RAG to user-selected group', [
            'rag_group_key' => $ragGroupKey,
        ]);

        return $processingOptions;
    }

    /**
     * A chat in a project searches the project's folder and no other. The
     * server sets the folder from the chat row, so a `ragGroupKey` in the
     * request cannot widen or move it.
     *
     * @param array<string, mixed> $processingOptions
     *
     * @return array<string, mixed>
     */
    private function withProject(array $processingOptions, StreamTurnRequest $turn, StreamTurnState $state): array
    {
        if ($turn->caller->isWidget() || $turn->caller->isGuest()) {
            return $processingOptions;
        }
        $project = $this->projects->forChat($state->chat, $turn->caller->clientTimezone);
        if (null === $project) {
            return $processingOptions;
        }

        $processingOptions['rag_group_key'] = $project->groupKey;
        $processingOptions['project_instructions'] = $project->instructions;
        $processingOptions['project_name'] = $project->name;
        $processingOptions['project_overview'] = $project->overview;
        $processingOptions[ProjectTurnContext::TURN_OPTION] = true;
        $processingOptions[ProjectTurnContext::CONTEXT_OPTION] = $project;

        return $processingOptions;
    }
}
