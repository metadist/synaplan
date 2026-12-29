<?php

declare(strict_types=1);

namespace App\Service\Memory;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Entity\User;
use App\Message\ExtractMemoriesCommand;
use App\Service\Message\PerfPipelineFlag;
use App\Service\Project\ProjectMemoryWall;
use Psr\Log\LoggerInterface;

/**
 * The memory-extraction job a chat turn queues once its answer exists.
 *
 * Built by the handler, dispatched either at once or — when the caller
 * persists the assistant message itself — after that write (#881), so
 * the worker never runs before the message it annotates exists.
 */
final readonly class PendingMemoryExtraction
{
    public function __construct(
        private MemoryExtractionDispatcher $memoryExtractionDispatcher,
        private PerfPipelineFlag $perfPipelineFlag,
        private LoggerInterface $logger,
        private ProjectMemoryWall $wall,
    ) {
    }

    /**
     * Queue the extraction for a finished turn, or hand it back when the
     * caller persists the outgoing assistant message first and dispatches
     * after that write (`defer_memory_extraction`, #881).
     *
     * @param array<int, array{role: string, content: string}|Message> $thread
     * @param array<string, mixed>                                     $memoryContext the turn's memories {@see ChatMemoryContextLoader::loadMemories()}
     * @param array<string, mixed>                                     $options       the turn options (`incognito`, `defer_memory_extraction`)
     *
     * @return ExtractMemoriesCommand|null the deferred command; null when it was dispatched or skipped
     */
    public function afterTurn(Message $message, string $aiResponse, array $thread, array $memoryContext, array $options): ?ExtractMemoriesCommand
    {
        $command = $this->build(
            $message,
            $aiResponse,
            $thread,
            $memoryContext['memories'] ?? [],
            (bool) ($memoryContext['disabledByRequest'] ?? false),
            (bool) ($memoryContext['disabledByUser'] ?? false),
            $memoryContext['requestDisableContext'] ?? [],
            !empty($options['incognito']),
        );

        if (!empty($options['defer_memory_extraction'])) {
            return $command;
        }

        $this->dispatch($command);

        return null;
    }

    /**
     * Build the (skip-aware) extraction payload without touching the bus.
     *
     * Honours the `PERF.V2_PIPELINE_ENABLED` kill switch and the same
     * disable flags used during context loading, so widgets and
     * operator-disabled users never trigger an extraction run.
     *
     * The reason for skipping is logged precisely. A request-level opt-out
     * (widget embed, guest-mode UI toggle, explicit `disable_memories`)
     * and a user disabling memories in their profile settings produce
     * different log messages, and the request-level case also carries the
     * specific lever (channel, classification source, flag value) in the
     * log context — operators don't have to spelunk through user records
     * to tell the cases apart.
     *
     * Returns either a ready-to-dispatch `ExtractMemoriesCommand` or
     * `null` when extraction must be skipped. Pair with
     * {@see dispatch()} to actually fire it. The
     * split exists so the StreamController can defer the dispatch until
     * after the outgoing assistant message is persisted (issue #881
     * race fix).
     *
     * @param array<int, array{role: string, content: string}|Message> $thread
     * @param array<int, array<string, mixed>>                         $loadedMemories
     * @param bool                                                     $disabledByRequest     true when the caller (widget channel / `disable_memories` option) opted out
     * @param bool                                                     $disabledByUser        true when the user's profile setting has memories disabled
     * @param array<string, mixed>                                     $requestDisableContext optional log context describing which request-level lever fired (channel, classification source, disable_memories flag) — built by {@see ChatMemoryContextLoader::loadMemories()}
     * @param bool                                                     $incognito             true for incognito turns: memories were READ normally, but nothing from the conversation may be extracted/written
     */
    public function build(
        Message $message,
        string $aiResponse,
        array $thread,
        array $loadedMemories,
        bool $disabledByRequest,
        bool $disabledByUser,
        array $requestDisableContext = [],
        bool $incognito = false,
    ): ?ExtractMemoriesCommand {
        $skipped = $this->skipReason($message, $disabledByRequest, $disabledByUser, $requestDisableContext, $incognito);
        if (null !== $skipped) {
            $this->logger->info($skipped[0], array_merge(['user_id' => Message::personOf($message)], $skipped[1]));

            return null;
        }

        $threadSnapshot = $this->normalizeThreadForQueue($thread);

        return new ExtractMemoriesCommand(
            messageId: $message->getId(),
            userId: Message::personOf($message),
            aiResponse: $aiResponse,
            threadSnapshot: $threadSnapshot,
            relevantMemories: $loadedMemories,
        );
    }

    /**
     * Whether the finished turn will queue the job. The chat system prompt
     * tells the model how memories change on exactly these turns (#3370).
     *
     * @param array<string, mixed> $memoryContext the turn's memories {@see ChatMemoryContextLoader::loadMemories()}
     * @param array<string, mixed> $options       the turn options (`incognito`)
     */
    public function queues(Message $message, array $memoryContext, array $options): bool
    {
        return null === $this->skipReason(
            $message,
            (bool) ($memoryContext['disabledByRequest'] ?? false),
            (bool) ($memoryContext['disabledByUser'] ?? false),
            [],
            !empty($options['incognito']),
        );
    }

    /**
     * Forward a prepared extraction command to the messenger bus.
     *
     * Thin proxy around {@see MemoryExtractionDispatcher::dispatch()} so
     * the synchronous (non-deferred) handler paths inside this class can
     * keep their existing call sites. The deferred SSE path lives in
     * {@see \App\Controller\StreamController} and goes through the same
     * dispatcher service directly to avoid duplicating the dispatch +
     * log + swallow contract (Copilot review of PR #939).
     */
    public function dispatch(?ExtractMemoriesCommand $command): void
    {
        $this->memoryExtractionDispatcher->dispatch($command);
    }

    /**
     * Why the turn queues no job, as the log line and its context, or null
     * when it queues one.
     *
     * @param array<string, mixed> $requestDisableContext
     *
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function skipReason(Message $message, bool $disabledByRequest, bool $disabledByUser, array $requestDisableContext, bool $incognito): ?array
    {
        if ($this->wall->holds($message)) {
            return ['Memory extraction skipped: the message belongs to a project', ['reason' => ProjectMemoryWall::REASON]];
        }

        if ($incognito) {
            // Incognito is read-only for memories: extraction would persist
            // conversation content to Qdrant, which the mode forbids. (Also,
            // the transient message has no id for the queued command.)
            return ['ChatHandler: Incognito turn — memory extraction skipped', []];
        }

        if (null === $message->getId()) {
            // The job references the stored message. Live voice hands over a
            // message that was never stored when its transcript row could not
            // be written; the turn is answered, its memories are not mined.
            return ['Memory extraction skipped: the message was never stored', []];
        }

        if ($message->isContinuationRequest()) {
            // The request for the rest of a cut-off answer is an internal
            // sentence: the person said nothing new in it.
            return ['Memory extraction skipped: the turn continues a cut-off answer', []];
        }

        if ($disabledByRequest) {
            return ['ChatHandler: Memory extraction disabled by request, skipping', $requestDisableContext];
        }

        if ($disabledByUser) {
            return ['ChatHandler: Memory extraction disabled by user setting, skipping', []];
        }

        if (!$this->perfPipelineFlag->isEnabled(Message::personOf($message))) {
            // Phase 4 kill switch: the operator has disabled the v2 perf
            // pipeline for this user (or globally). Skip memory extraction
            // entirely rather than reviving the inline path. Memories will
            // still get picked up the next time the user sends a message
            // with the flag re-enabled.
            return ['ChatHandler: PERF.V2_PIPELINE disabled — skipping memory extraction', []];
        }

        return null;
    }

    /**
     * Flatten a thread (which may mix Message entities and plain arrays) into
     * a JSON-serialisable shape that survives the messenger queue boundary.
     *
     * Doctrine entities cannot be safely serialised — their lazy proxies
     * carry an EntityManager reference that is invalid in the worker. The
     * extraction flow only needs `role`+`content`, so reduce to that.
     *
     * @return array<int, array{role: string, content: string}>
     */
    private function normalizeThreadForQueue(array $thread): array
    {
        $out = [];
        foreach ($thread as $entry) {
            if ($entry instanceof Message) {
                if ($this->wall->holds($entry)) {
                    // Written in a project, before the chat left it: not input to personal memory.
                    continue;
                }
                if (null !== $entry->getMeta(MessageMeta::KEY_MEMORY_SUPERSEDED)) {
                    // States a memory the person changed or deleted since: read again, it would come back (#3527).
                    continue;
                }
                $out[] = [
                    'role' => 'IN' === $entry->getDirection() ? 'user' : 'assistant',
                    'content' => $entry->getText(),
                ];
                continue;
            }

            if (is_array($entry)) {
                $role = (string) ($entry['role'] ?? 'user');
                $content = $entry['content'] ?? '';
                if (!is_string($content)) {
                    // Some callers (vision messages) embed multi-part arrays
                    // as content. Encode them so the worker can still see the
                    // text portion without re-implementing the multimodal
                    // parser. Fall back to JSON if encoding succeeds.
                    $encoded = json_encode($content);
                    $content = false === $encoded ? '' : $encoded;
                }
                $out[] = ['role' => $role, 'content' => $content];
            }
        }

        return $out;
    }
}
