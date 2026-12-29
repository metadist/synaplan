<?php

declare(strict_types=1);

namespace App\Service\Chat\Run;

use App\Entity\Message;
use App\Repository\MessageRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Feature service for resumable chat turns — the only entry point controllers
 * use, so no controller has to know about Redis (see AGENTS-DEV).
 *
 * Write side: {@see self::begin()} hands out a {@see ChatRunRecorder} that the
 * streaming controller feeds with every SSE event it emits.
 * Read side: {@see self::describeActiveForChat()} lets a history response point
 * a returning client at a still-running turn, and {@see self::authorize()}
 * gates the re-attach endpoint.
 */
final readonly class ChatRunService
{
    /**
     * A run whose heartbeat is older than this is treated as abandoned: the
     * generating worker died (deploy, crash, OOM) without ever reaching a
     * terminal state, so a client waiting on it must be released instead of
     * hanging until the TTL expires.
     *
     * The heartbeat is NOT a timer — {@see ChatRunRecorder} only touches the run
     * when it records an event. A live turn can therefore be silent for a long
     * while (media generation, a slow tool call, a large context's
     * time-to-first-token), and a tight window would declare exactly those runs
     * dead: resume would be withheld and an attached client dropped mid-answer.
     * The window is sized for the silence a healthy turn can produce, since the
     * cost of being late here is only a delayed fallback to the history poll.
     */
    public const STALE_AFTER_SECONDS = 300;

    private const USER_KEY = 'user:';

    public function __construct(
        private ChatRunBuffer $buffer,
        private LoggerInterface $logger,
        private MessageRepository $messages,
    ) {
    }

    public static function ownerKeyForUser(int $userId): string
    {
        return self::USER_KEY.$userId;
    }

    public static function ownerKeyForGuest(string $sessionId): string
    {
        return 'guest:'.$sessionId;
    }

    public static function ownerKeyForWidget(string $sessionId): string
    {
        return 'widget:'.$sessionId;
    }

    /**
     * Open a run for one turn, or null when Redis did not accept the record —
     * in that case the turn simply streams without resume support, exactly as
     * it did before this feature existed.
     */
    public function begin(string $ownerKey, ?int $chatId, string $trackId, ?string $runId = null, ?int $continuesMessageId = null): ?ChatRunRecorder
    {
        $id = null !== $runId && '' !== $runId ? $runId : Uuid::v4()->toRfc4122();
        $run = new ChatRun($id, $ownerKey, $chatId, $trackId, $continuesMessageId);

        if (!$this->buffer->save($run)) {
            $this->logger->warning('ChatRunService: could not open a resumable run, streaming without resume', [
                'chat_id' => $chatId,
                'track_id' => $trackId,
            ]);

            return null;
        }

        return new ChatRunRecorder($run, $this->buffer, $this->logger);
    }

    /**
     * Resolve a run for a re-attach request, or null when it does not exist or
     * belongs to somebody else. Ownership is compared in constant time so the
     * endpoint cannot be used to probe for foreign run ids.
     */
    public function authorize(string $runId, string $ownerKey): ?ChatRun
    {
        $run = $this->buffer->find($runId);
        if (null === $run) {
            return null;
        }

        if (!hash_equals($run->getOwnerKey(), $ownerKey)) {
            $this->logger->warning('ChatRunService: rejected a re-attach for a foreign run', [
                'run_id' => $runId,
            ]);

            return null;
        }

        return $run;
    }

    public function find(string $runId): ?ChatRun
    {
        return $this->buffer->find($runId);
    }

    /**
     * @return list<array{seq: int, payload: string}>
     */
    public function readEvents(string $runId, int $fromSeq = 0): array
    {
        return $this->buffer->readEvents($runId, $fromSeq);
    }

    public function isStale(ChatRun $run): bool
    {
        return !$run->isTerminal() && (time() - $run->getUpdated()) > self::STALE_AFTER_SECONDS;
    }

    /**
     * Whether a turn of this chat is still being written, whoever started it.
     */
    public function isAnsweringInChat(int $chatId): bool
    {
        return null !== $this->writingIn($chatId);
    }

    /** The turn that writes an answer in this chat right now, whoever started it. */
    public function writingIn(int $chatId): ?ChatRun
    {
        $run = $this->buffer->findActiveForChat($chatId);

        return null !== $run && !$this->isStale($run) ? $run : null;
    }

    /** The message this turn answers. */
    public function questionOf(ChatRun $run): ?Message
    {
        return $this->messageOf($run, 'IN');
    }

    /** The answer of this turn, once its row is stored. */
    public function replyOf(ChatRun $run): ?Message
    {
        return $this->messageOf($run, 'OUT');
    }

    /** Whether the answer to this question is being written by a turn of its chat right now. */
    public function isAnswering(Message $question): bool
    {
        $run = $this->buffer->findActiveForChat((int) $question->getChatId());

        return null !== $run && !$this->isStale($run) && self::isTurnOf($run, $question);
    }

    /**
     * The question whose answer broke off in this chat: the process that
     * wrote it is gone, and nothing of an answer was stored.
     */
    public function brokenOffIn(int $chatId): ?Message
    {
        $run = $this->buffer->findActiveForChat($chatId);
        if (null === $run || !$this->isStale($run) || null !== $this->replyOf($run)) {
            return null;
        }
        foreach ($this->messages->findBy(['chatId' => $chatId, 'trackingId' => (int) $run->getTrackId(), 'direction' => 'IN', 'status' => 'processing']) as $question) {
            if (self::isTurnOf($run, $question)) {
                return $question;
            }
        }

        return null;
    }

    /**
     * Chats of one owner with a turn generating right now, so the chat list can
     * show where an answer is still being written after the user moved on.
     *
     * @return list<int>
     */
    public function activeChatIds(string $ownerKey): array
    {
        return $this->buffer->findActiveChatIdsForOwner($ownerKey);
    }

    /**
     * Describe a chat's still-running turn for the history response, so a
     * client that reloaded (and therefore lost the run id) can paint the text
     * produced so far and re-attach to the live stream.
     *
     * `replyMessageId` is the answer the turn already stored while it still
     * runs (a spoken reply is made after the text). The re-attach replays that
     * answer, so a client leaves the stored copy out.
     *
     * `continuesMessageId` is set when the run writes the rest of a cut-off
     * answer: `partialText` is then only that rest, and it belongs into the
     * bubble of that answer.
     *
     * @return array{runId: string, trackId: string, lastSeq: int, partialText: string, replyMessageId: int|null, continuesMessageId: int|null}|null
     */
    public function describeActiveForChat(int $chatId, string $ownerKey): ?array
    {
        $run = $this->buffer->findActiveForChat($chatId);
        if (null === $run || !hash_equals($run->getOwnerKey(), $ownerKey) || $this->isStale($run)) {
            return null;
        }

        $lastSeq = 0;
        $partialText = '';
        foreach ($this->buffer->readEvents($run->getRunId()) as $event) {
            $lastSeq = $event['seq'];

            $decoded = json_decode($event['payload'], true);
            if (is_array($decoded) && 'data' === ($decoded['status'] ?? null) && is_string($decoded['chunk'] ?? null)) {
                $partialText .= $decoded['chunk'];
            }
        }

        return [
            'runId' => $run->getRunId(),
            'trackId' => $run->getTrackId(),
            'lastSeq' => $lastSeq,
            'partialText' => $partialText,
            'replyMessageId' => $this->replyOf($run)?->getId(),
            // As the client asked for it: the turn checks it, a page only
            // matches it against a message it has loaded.
            'continuesMessageId' => $run->getContinuesMessageId(),
        ];
    }

    /** The app of each person numbers their turns, so two people in one chat can have the same number. */
    private function messageOf(ChatRun $run, string $direction): ?Message
    {
        if (null === $run->getChatId() || !ctype_digit($run->getTrackId())) {
            return null;
        }
        foreach ($this->messages->findBy(['chatId' => $run->getChatId(), 'trackingId' => (int) $run->getTrackId(), 'direction' => $direction]) as $message) {
            if (self::isTurnOf($run, $message)) {
                return $message;
            }
        }

        return null;
    }

    private static function isTurnOf(ChatRun $run, Message $message): bool
    {
        return $run->getTrackId() === (string) $message->getTrackingId()
            && (!str_starts_with($run->getOwnerKey(), self::USER_KEY) || self::ownerKeyForUser(Message::personOf($message)) === $run->getOwnerKey());
    }
}
