<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Chat;
use App\Entity\Message;
use App\Entity\User;
use App\Repository\ChatRepository;
use App\Repository\MessageMetaRepository;
use App\Repository\MessageRepository;
use App\Service\Run\RunDelivery;
use App\Service\Run\RunKeys;
use App\Service\Run\RunKeyspace;
use App\Service\Run\RunStoreUnavailable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Posts a finished chat run into its chat, once, on the server. The text is
 * what the run already said while it worked, then its answer when that was
 * not said as it came; a run that ended without one gets the one true
 * sentence for why it ended, except where nothing is left to explain
 * ({@see last()}).
 * What starts once it is posted is in {@see ChatRunFollowUp}.
 *
 * A run in somebody else's chat posts under the question its person asked
 * there, also when they were removed while it worked: the result stays. When
 * their account is deleted meanwhile, nothing is posted. A run that ended
 * because others came into the chat posts the reason alone: what it said was
 * for one person, and nobody else has read it yet.
 */
final readonly class ChatRunDelivery
{
    public const META = 'chat_run_id';

    /** Posting takes milliseconds. A worker that has not posted by then died at it or is held up. */
    private const AWAIT_SECONDS = 3;

    /** A worker that fails at it wakes nobody, so the waiting stream looks again by itself. */
    private const LOOK_AGAIN_MS = 500;

    private RunDelivery $once;

    public function __construct(
        RunKeys $keys,
        private ChatRepository $chats,
        private MessageRepository $messages,
        private MessageMetaRepository $metas,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private ChatRunFollowUp $followUp,
        private ChatRunEvents $events,
    ) {
        $this->once = new RunDelivery($keys, RunKeyspace::runs());
    }

    public function deliver(ChatRunState $state): bool
    {
        // An incognito run has no chat to post into: its tab reads the answer
        // from the run, and nothing is remembered or summarized.
        if (!$state->isTerminal() || null !== $state->incognito) {
            return false;
        }

        $answered = null;
        $delivered = $this->once->once($state->runId, function () use ($state, &$answered): void {
            $chat = $this->chats->find($state->chatId);
            $question = $this->question($state);
            if (!$chat instanceof Chat || ($chat->getUserId() !== $state->userId && (null === $question || !$this->em->getRepository(User::class)->exists($state->userId)))) {
                return;
            }
            if ($this->continued($state)) {
                return;
            }
            $this->followUp->afterAnswer($state, $chat, $this->post($state, $chat, $question));
            $answered = $chat;
        });
        if ($delivered) {
            $this->events->posted($state->runId);
        }
        if ($answered instanceof Chat) {
            $this->followUp->afterDelivery($state, $answered);
        }

        return $delivered;
    }

    /**
     * For the stream that followed the run: posts the answer, or waits while
     * the worker posts it. The stream goes on to write the same message and
     * chat. Written beside the worker, the two locked each other out, the
     * database ended one of them, and the page showed an error under an
     * answer that was stored.
     *
     * @throws RunStoreUnavailable when the store did not answer
     */
    public function deliverOrAwait(ChatRunState $state): void
    {
        $until = $this->clock->now()->getTimestamp() + self::AWAIT_SECONDS;
        while (true) {
            // Read before the look, so a post in between still ends the wait.
            $seen = $this->events->last($state->runId);
            if ($this->deliver($state) || $this->isDone($state) || $this->clock->now()->getTimestamp() >= $until) {
                return;
            }
            $this->events->await($state->runId, $seen, self::LOOK_AGAIN_MS);
        }
    }

    /** Whether nothing is left to post: the answer is in its chat, or this run has none to post into. */
    public function isDone(ChatRunState $state): bool
    {
        return !$state->isTerminal() || null !== $state->incognito || $this->once->wasDelivered($state->runId);
    }

    public static function text(ChatRunState $state): string
    {
        if (ChatRunEnd::ChatShared === $state->end) {
            return ChatRunEnd::ChatShared->sentence($state->locale);
        }
        $text = self::answered($state);
        foreach ([$state->note ?? '', ChatRunRebuilt::note($state)] as $note) {
            if ('' !== trim($note)) {
                $text .= self::gap($text).$note;
            }
        }

        return $text;
    }

    /** The part of {@see text()} a stream that showed everything the run said has not shown yet. */
    public static function rest(ChatRunState $state): string
    {
        $text = self::text($state);
        if (str_starts_with($text, $state->said)) {
            return substr($text, \strlen($state->said));
        }

        return ('' === trim($state->said) ? '' : self::gap($state->said)).$text;
    }

    /**
     * What stays in the chat when the run is continued: what it said and its
     * answer, without the sentence for why it ended and without the note.
     */
    public static function kept(ChatRunState $state): string
    {
        return self::join($state->said, null !== $state->answer && '' !== trim($state->answer) ? $state->answer : '');
    }

    /** What the run said, then its answer when that was not said as it came. */
    private static function answered(ChatRunState $state): string
    {
        return self::join($state->said, self::last($state));
    }

    private static function join(string $said, string $last): string
    {
        if ('' === trim($said)) {
            return $last;
        }
        if (str_ends_with(rtrim($said), rtrim($last))) {
            return $said;
        }

        return $said.self::gap($said).$last;
    }

    private static function gap(string $text): string
    {
        return str_ends_with($text, "\n\n") ? '' : "\n\n";
    }

    /**
     * The answer, or the sentence for why the run ended without one. A stop by
     * its person adds nothing, and neither does their answer in a chat message
     * or a run whose answer is the media it made.
     */
    private static function last(ChatRunState $state): string
    {
        if (null !== $state->answer && '' !== trim($state->answer)) {
            return $state->answer;
        }
        $end = $state->end ?? ChatRunEnd::NoProgress;
        if (ChatRunEnd::StoppedByUser === $end || ChatRunEnd::AnsweredInChat === $end) {
            return '';
        }
        if (ChatRunEnd::Answered === $end && ChatRunMediaBook::hasFile($state)) {
            return '';
        }
        $sentence = $end->sentence($state->locale, $state->shared);

        return '' !== $sentence ? $sentence : ChatRunEnd::NoProgress->sentence($state->locale);
    }

    private function post(ChatRunState $state, Chat $chat, ?Message $question): Message
    {
        $now = $this->clock->now()->getTimestamp();
        $reply = $this->replyRow($state)
            ?? $this->metas->findMessageInChatByMeta((int) $chat->getId(), self::META, $state->runId)
            ?? (new Message())
                ->setUserId($chat->getUserId())
                ->setAuthorId(null === $question ? null : Message::personOf($question))
                ->setChat($chat)
                ->setTrackingId($now)
                ->setProviderIndex('CHAT_RUN')
                ->setUnixTimestamp($now)
                ->setDateTime(date('YmdHis', $now))
                ->setMessageType('WEB')
                ->setFile(0)
                ->setTopic('CHAT')
                ->setLanguage(substr($state->locale, 0, 2))
                ->setDirection('OUT');
        $reply->setText(self::text($state))
            ->setStatus('complete')
            ->setMeta(self::META, $state->runId);
        ChatRunUsage::attach($reply, $state);
        $this->em->persist($reply);
        $question?->setStatus('complete');
        $chat->updateTimestamp();
        $this->em->flush();

        return $reply;
    }

    /** The message the person asked in, when it is theirs and in this run's chat. */
    private function question(ChatRunState $state): ?Message
    {
        return $this->ownRow($state, $state->incomingMessageId, 'IN');
    }

    /** The message the turn wrote for the answer, when it is an answer to this person in this run's chat. */
    private function replyRow(ChatRunState $state): ?Message
    {
        return $this->ownRow($state, $state->replyMessageId, 'OUT');
    }

    /**
     * Whether the message belongs to a run that went on from this one: a late
     * delivery leaves its answer alone. An earlier run named there is the one
     * this run went on from. Ids sort by the time a run started.
     */
    private function continued(ChatRunState $state): bool
    {
        return strcmp($this->replyRow($state)?->getMeta(self::META) ?? '', $state->runId) > 0;
    }

    private function ownRow(ChatRunState $state, ?int $id, string $direction): ?Message
    {
        $row = null === $id ? null : $this->messages->find($id);
        if (!$row instanceof Message || $row->getChatId() !== $state->chatId || Message::personOf($row) !== $state->userId || $direction !== $row->getDirection()) {
            return null;
        }

        return $row;
    }
}
