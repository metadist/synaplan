<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\Message;
use App\Repository\MessageRepository;

/**
 * The text an operator reviews, copied when the report is made. The content
 * can change or disappear afterwards; the snapshot keeps what was reported.
 */
final readonly class ReportSnapshot
{
    /** Messages of a shared chat kept as context, newest last. */
    private const CONTEXT_MESSAGES = 40;
    private const MESSAGE_CHARS = 4000;
    private const TOTAL_CHARS = 30000;

    public function __construct(private MessageRepository $messages)
    {
    }

    /**
     * An AI answer in the reporter's own chat: the answer and the question that led to it.
     */
    public function ofAnswer(Message $answer): string
    {
        $lines = [];
        $question = $this->messages->findQuestionBefore($answer);
        if (null !== $question) {
            $lines[] = self::line($question);
        }
        $lines[] = self::line($answer);

        return self::cap(implode("\n\n", $lines));
    }

    /**
     * Shared content: the reported message (when there is one) and the latest messages of the chat.
     */
    public function ofChat(Chat $chat, ?Message $reported): string
    {
        // A hidden row is an internal request, not something a person wrote.
        $recent = array_values(array_filter(array_reverse($this->messages->findBy(
            ['chatId' => $chat->getId()],
            ['unixTimestamp' => 'DESC', 'id' => 'DESC'],
            self::CONTEXT_MESSAGES,
        )), static fn (Message $m): bool => !$m->isHidden()));
        $parts = ['Chat: '.($chat->getTitle() ?? '(untitled)')];
        if (null !== $reported) {
            $parts[] = "Reported message:\n".self::line($reported);
        }
        $parts[] = "Latest messages:\n".implode("\n\n", array_map(self::line(...), $recent));

        return self::cap(implode("\n\n---\n\n", $parts));
    }

    public function ofFile(File $file): string
    {
        return sprintf('File: %s (%s, %d bytes)', $file->getFileName(), $file->getFileMime(), $file->getFileSize());
    }

    private static function line(Message $message): string
    {
        $who = 'IN' === $message->getDirection() ? 'Person' : 'AI';
        $text = trim($message->getText());
        if (mb_strlen($text) > self::MESSAGE_CHARS) {
            $text = mb_substr($text, 0, self::MESSAGE_CHARS).' […]';
        }

        return sprintf('[%s #%d] %s', $who, (int) $message->getId(), '' === $text ? '(no text)' : $text);
    }

    private static function cap(string $text): string
    {
        return mb_strlen($text) > self::TOTAL_CHARS ? mb_substr($text, 0, self::TOTAL_CHARS).' […]' : $text;
    }
}
