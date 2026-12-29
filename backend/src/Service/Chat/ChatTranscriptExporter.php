<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\Chat;
use App\Entity\Message;
use App\Service\Message\MessageVersionService;
use App\Service\Message\PersonalThinking;
use App\Service\Usage\ContinuedAnswerUsage;

/**
 * One chat as Markdown, JSON, or a plain-text PDF. "You" is what the reader
 * of the file wrote, and nobody else's message.
 */
final class ChatTranscriptExporter
{
    private const YOU = 'You';
    private const ASSISTANT = 'Assistant';
    private const SOMEBODY = 'Another person';

    /** A line in a message that reads like the heading of a message in this file. */
    private const LIKE_A_HEADING = '/^( {0,3})(?=##[ \t]+(?:(?:'.self::YOU.'|'.self::ASSISTANT.'|'.self::SOMEBODY.')[ \t]*(?:·.*)?|.*·[ \t]*\d{14}[ \t]*)\r?$)/miu';

    /**
     * @param list<Message>                 $messages oldest first
     * @param int                           $readerId who the file is written for
     * @param (\Closure(int): ?string)|null $nameOf   see {@see self::markdownParts()}
     */
    public function markdown(Chat $chat, array $messages, int $readerId, ?\Closure $nameOf = null): string
    {
        return implode('', iterator_to_array($this->markdownParts($chat->getTitle(), $messages, $readerId, $nameOf), false));
    }

    /**
     * The same text piece by piece, for a chat too long to hold at once.
     *
     * A chat can hold questions of several people. Only the reader's own are
     * headed "You"; another person's are headed with what `$nameOf` says of
     * them, or "Another person". The file has no cost of an answer that
     * somebody else asked for: each person sees only their own.
     *
     * @param iterable<Message>             $messages oldest first
     * @param int                           $readerId who the file is written for
     * @param (\Closure(int): ?string)|null $nameOf   the name of another person, on one line
     *
     * @return \Generator<int, string>
     */
    public function markdownParts(?string $title, iterable $messages, int $readerId, ?\Closure $nameOf = null): \Generator
    {
        // The file ends with one line break, so a piece's last blanks wait for the next one.
        $blank = '';
        $piece = '# '.($title ?: 'Chat')."\n\n";
        foreach ($messages as $message) {
            if (!$this->include($message)) {
                continue;
            }
            $text = rtrim($blank.$piece);
            $blank = substr($blank.$piece, \strlen($text));
            yield $text;
            $piece = $this->markdownMessage($message, $readerId, $nameOf);
        }

        yield rtrim($blank.$piece)."\n";
    }

    /**
     * @param (\Closure(int): ?string)|null $nameOf
     */
    private function markdownMessage(Message $message, int $readerId, ?\Closure $nameOf): string
    {
        $isAnswer = 'IN' !== $message->getDirection();
        $when = $message->getDateTime();
        $model = trim((string) $message->getMeta('ai_chat_model'));
        $cost = trim((string) self::costFor($readerId, $message));
        $lines = ['## '.($isAnswer ? self::ASSISTANT : self::asker($message, $readerId, $nameOf)).('' !== $when ? ' · '.$when : '')];
        if ($isAnswer && '' !== $model) {
            $lines[] = 'Model: '.$model.('' !== $cost ? ' · Cost: '.$cost : '');
        }
        $steps = $this->stepSummary($message);
        if ('' !== $steps) {
            $lines[] = 'Steps: '.$steps;
        }

        // Nobody writes a heading into their message that puts words into the mouth of somebody else.
        $words = trim(PersonalThinking::text($readerId, $message, together: true));
        $text = preg_replace(self::LIKE_A_HEADING, '$1\\\\', $words) ?? $words;

        return implode("\n", [...$lines, '', $text, '', '']);
    }

    /**
     * @param (\Closure(int): ?string)|null $nameOf
     */
    private static function asker(Message $message, int $readerId, ?\Closure $nameOf): string
    {
        $author = Message::personOf($message);
        if ($author === $readerId) {
            return self::YOU;
        }
        $name = (null === $nameOf ? null : $nameOf($author)) ?? '';

        // Letters only: a person called "**You**" or "Assistant" does not speak as the reader or as the AI.
        return \in_array(mb_strtolower((string) preg_replace('/[^\p{L}]+/u', '', $name)), ['', mb_strtolower(self::YOU), mb_strtolower(self::ASSISTANT)], true) ? self::SOMEBODY : $name;
    }

    /** What the reader spent on this answer; null when somebody else asked for it. */
    private static function costFor(int $readerId, Message $message): ?string
    {
        return Message::personOf($message) === $readerId ? ContinuedAnswerUsage::chatCost($message) : null;
    }

    /**
     * @param list<Message> $messages
     * @param int           $readerId who the file is written for
     *
     * @return array<string, mixed>
     */
    public function jsonDocument(Chat $chat, array $messages, int $readerId): array
    {
        $rows = [];
        foreach ($messages as $message) {
            $rows[] = [
                'id' => $message->getId(),
                'role' => 'IN' === $message->getDirection() ? 'user' : 'assistant',
                'text' => PersonalThinking::text($readerId, $message, together: true),
                'timestamp' => $message->getUnixTimestamp(),
                'model' => $message->getMeta('ai_chat_model'),
                'cost' => self::costFor($readerId, $message),
                'active' => $this->include($message),
                'versionGroup' => $message->getMeta(MessageVersionService::VERSION_GROUP),
                'editGroup' => $message->getMeta(MessageVersionService::EDIT_GROUP),
            ];
        }

        return [
            'title' => $chat->getTitle(),
            'archived' => $chat->isArchived(),
            'tags' => $chat->getTags(),
            'messages' => $rows,
        ];
    }

    /**
     * @param list<Message>                 $messages
     * @param int                           $readerId who the file is written for
     * @param (\Closure(int): ?string)|null $nameOf   see {@see self::markdownParts()}
     */
    public function pdf(Chat $chat, array $messages, int $readerId, ?\Closure $nameOf = null): string
    {
        return (new PlainTextPdf())->render($chat->getTitle() ?: 'Chat', $this->markdown($chat, $messages, $readerId, $nameOf));
    }

    private function include(Message $message): bool
    {
        if ($message->isHidden()) {
            return false;
        }
        if ('0' === $message->getMeta(MessageVersionService::VERSION_SELECTED)) {
            return false;
        }
        if ('0' === $message->getMeta(MessageVersionService::EDIT_SELECTED)) {
            return false;
        }
        if ('1' === $message->getMeta(MessageVersionService::BRANCH_INACTIVE)) {
            return false;
        }
        if ('1' === $message->getMeta(MessageVersionService::AGAIN_QUESTION)) {
            return false;
        }

        return true;
    }

    private function stepSummary(Message $message): string
    {
        $raw = $message->getMeta('task_plan');
        if (!is_string($raw) || '' === $raw) {
            return '';
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_array($decoded['cards'] ?? null)) {
            return '';
        }
        $parts = [];
        foreach ($decoded['cards'] as $card) {
            if (!is_array($card)) {
                continue;
            }
            $name = is_string($card['capability'] ?? null) ? $card['capability'] : 'step';
            $state = is_string($card['state'] ?? null) ? $card['state'] : '';
            $parts[] = '' !== $state ? $name.' ('.$state.')' : $name;
        }

        return implode(', ', $parts);
    }
}
