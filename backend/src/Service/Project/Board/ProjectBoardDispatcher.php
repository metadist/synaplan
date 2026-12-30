<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\Chat;
use App\Entity\Message;
use App\Message\ExtractProjectItemsCommand;
use App\Message\ExtractProjectItemsFromTalkCommand;
use App\Message\ExtractProjectItemsWhileAskingCommand;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues the board's extraction once an answer in a project chat is
 * stored. Whose words count is {@see ProjectBoardVoices}: with the board off,
 * outside a project or for anybody else, nothing is queued. A failed dispatch
 * is logged and never reaches the answer.
 *
 * An answer that asks the person something back is not stored until they
 * reply, which may be days later or never. What they said is read for the
 * board when the question is asked, so it does not wait for that reply.
 *
 * What the person says to the others in a chat gets no answer at all. It is
 * read for the board by itself.
 */
final readonly class ProjectBoardDispatcher
{
    /** What a person answers on question cards is short; the rest is cut. */
    private const ANSWERED_CHARS = 2000;

    public function __construct(
        private ProjectBoardVoices $voices,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param int    $personId who was answered; not always the owner of the chat
     * @param string $answered what the person answered when the assistant asked them back, or ''
     */
    public function afterAnswer(?Chat $chat, int $personId, string $answered = ''): void
    {
        $chatId = $chat?->getId();
        if (null === $chatId || null === $this->voices->projectOf($chat, $personId)) {
            return;
        }

        try {
            $this->bus->dispatch(new ExtractProjectItemsCommand($chatId, $personId, mb_substr($answered, 0, self::ANSWERED_CHARS)));
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBoardDispatcher: dispatch failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    /** What a person said to the others, without the AI. */
    public function afterTalk(?Chat $chat, Message $message, bool $reworded = false): void
    {
        $chatId = $chat?->getId();
        $personId = Message::personOf($message);
        if (null === $chatId || '' === trim($message->getText()) || null === $this->voices->projectOf($chat, $personId)) {
            return;
        }

        try {
            $this->bus->dispatch(new ExtractProjectItemsFromTalkCommand($chatId, $personId, (int) $message->getId(), $reworded));
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBoardDispatcher: dispatch failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param string $asked    what the assistant asked the person, as one text
     * @param string $answered what the person answered on the cards before this one, or ''
     */
    public function whileAsking(int $chatId, int $userId, string $runId, string $asked, string $answered = ''): void
    {
        if (!$this->voices->hasIn($chatId, $userId)) {
            return;
        }

        try {
            $this->bus->dispatch(new ExtractProjectItemsWhileAskingCommand($chatId, $userId, $runId, $asked, mb_substr($answered, 0, self::ANSWERED_CHARS)));
        } catch (\Throwable $e) {
            $this->logger->warning('ProjectBoardDispatcher: dispatch failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }
}
