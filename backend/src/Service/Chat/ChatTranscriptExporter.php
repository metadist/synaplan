<?php

declare(strict_types=1);

namespace App\Service\Chat;

use App\Entity\Chat;
use App\Entity\Message;
use App\Service\Message\MessageVersionService;
use App\Service\Usage\ContinuedAnswerUsage;

/**
 * One chat as Markdown, JSON, or a plain-text PDF.
 */
final class ChatTranscriptExporter
{
    /**
     * @param list<Message> $messages oldest first
     */
    public function markdown(Chat $chat, array $messages): string
    {
        return implode('', iterator_to_array($this->markdownParts($chat->getTitle(), $messages), false));
    }

    /**
     * The same text piece by piece, for a chat too long to hold at once.
     *
     * @param iterable<Message> $messages oldest first
     *
     * @return \Generator<int, string>
     */
    public function markdownParts(?string $title, iterable $messages): \Generator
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
            $piece = $this->markdownMessage($message);
        }

        yield rtrim($blank.$piece)."\n";
    }

    private function markdownMessage(Message $message): string
    {
        $role = 'IN' === $message->getDirection() ? 'You' : 'Assistant';
        $when = $message->getDateTime();
        $model = trim((string) $message->getMeta('ai_chat_model'));
        $cost = trim((string) ContinuedAnswerUsage::chatCost($message));
        $lines = ['## '.$role.('' !== $when ? ' · '.$when : '')];
        if ('Assistant' === $role && '' !== $model) {
            $lines[] = 'Model: '.$model.('' !== $cost ? ' · Cost: '.$cost : '');
        }
        $steps = $this->stepSummary($message);
        if ('' !== $steps) {
            $lines[] = 'Steps: '.$steps;
        }

        return implode("\n", [...$lines, '', trim($message->getText()), '', '']);
    }

    /**
     * @param list<Message> $messages
     *
     * @return array<string, mixed>
     */
    public function jsonDocument(Chat $chat, array $messages): array
    {
        $rows = [];
        foreach ($messages as $message) {
            $rows[] = [
                'id' => $message->getId(),
                'role' => 'IN' === $message->getDirection() ? 'user' : 'assistant',
                'text' => $message->getText(),
                'timestamp' => $message->getUnixTimestamp(),
                'model' => $message->getMeta('ai_chat_model'),
                'cost' => ContinuedAnswerUsage::chatCost($message),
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
     * @param list<Message> $messages
     */
    public function pdf(Chat $chat, array $messages): string
    {
        return (new PlainTextPdf())->render($chat->getTitle() ?: 'Chat', $this->markdown($chat, $messages));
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
