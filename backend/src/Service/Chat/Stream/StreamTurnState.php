<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\Chat;
use App\Entity\Message;
use App\Service\Infrastructure\PerfTimer;

/**
 * The working set of one streamed turn, filled step by step.
 *
 * A step that fails halfway leaves what it already created here, so the
 * error path can still store an error reply next to the incoming message.
 */
final class StreamTurnState
{
    /** The status the request behind "Continue response" is stored with and keeps. */
    public const CONTINUATION_STATUS = Message::STATUS_HIDDEN;

    public ?Chat $chat = null;

    public ?Message $incoming = null;

    /** The cut-off answer a continuation appends to. */
    public ?Message $continued = null;

    /** How the rest joins that answer. */
    public ?ContinuationSeam $seam = null;

    /**
     * The questions a run of this chat waited on when this message came in: the message answers them.
     *
     * @var list<array{id: string, text: string, options: list<string>, recommended: ?int, allowText: bool, multiple?: bool}>|null
     */
    public ?array $answeredQuestions = null;

    /** The quoted source message, once it is proven to belong to this chat and person. */
    public ?int $quotedMessageId = null;

    /** What the turn streams, from the moment a model may answer. */
    public ?StreamChunkRelay $relay = null;

    /** Only where several people write: keeps the others from starting an answer until this turn has its message stored. */
    public ?\Closure $unlock = null;

    /** What the turn processes: the person's text, or the continuation request. */
    public string $messageText;

    /** The chat id as sent; once files were attached, the reloaded message's chat id. */
    public int|string|null $chatId;

    /**
     * @param array{id: ?int, name: ?string, provider: ?string} $intendedChat the model the person picked, shown on an error reply
     */
    public function __construct(
        StreamTurnRequest $turn,
        public readonly PerfTimer $perfTimer,
        public readonly array $intendedChat,
    ) {
        $this->messageText = $turn->input->message;
        $this->chatId = $turn->chatId;
    }

    public function incoming(): Message
    {
        return $this->incoming ?? throw new \LogicException('The incoming message of this turn does not exist yet.');
    }

    /** A continuation that adds nothing: the answer it continued is whole again, with its last word. */
    public function dropContinuation(): void
    {
        if (null !== $this->continued && null !== $this->seam) {
            $this->continued->setText($this->seam->kept.$this->seam->dropped);
        }
    }

    /** The next one may write in the chat. Safe to call twice. */
    public function letNextIn(): void
    {
        $unlock = $this->unlock;
        $this->unlock = null;
        if (null !== $unlock) {
            $unlock();
        }
    }

    /**
     * The turn has its reply: the request takes the classified topic and
     * language and is complete. The request behind "Continue response" keeps
     * its topic and stays hidden, as it was stored, so no reader sees it.
     *
     * @param array<string, mixed> $classification
     */
    public function closeRequest(array $classification): void
    {
        $incoming = $this->incoming();
        if (null !== $this->continued) {
            $incoming->setStatus(self::CONTINUATION_STATUS);

            return;
        }

        $topic = $classification['topic'] ?? null;
        $language = $classification['language'] ?? null;
        $incoming->setTopic(\is_scalar($topic) ? (string) $topic : $incoming->getTopic());
        $incoming->setLanguage(\is_scalar($language) ? (string) $language : $incoming->getLanguage());
        $incoming->setStatus('complete');
    }
}
