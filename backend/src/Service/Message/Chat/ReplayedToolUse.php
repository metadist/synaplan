<?php

declare(strict_types=1);

namespace App\Service\Message\Chat;

use App\Entity\Message;
use App\Repository\RunStepRepository;
use App\Service\Chat\Loop\ChatRunDelivery;
use App\Service\Chat\Loop\ChatRunEvents;

/**
 * A note for the model on an earlier answer of a run: which tools the run
 * called to write it.
 *
 * An earlier answer is replayed as its text only. Without this note a model
 * asked "why did you search the web?" sees links but no search, and denies
 * the search it made. The note is built from the run's kept steps, so it is
 * the same on every turn and the prompt cache still hits.
 */
final readonly class ReplayedToolUse
{
    /** The longest search query the note repeats. */
    private const QUERY_CHARS = 160;

    public function __construct(
        private RunStepRepository $steps,
    ) {
    }

    /**
     * @param array<int, Message|array{role: string, content: string}> $thread
     *
     * @return array<int, string> assistant messageId => note
     */
    public function notes(array $thread): array
    {
        $replies = [];
        foreach ($thread as $message) {
            if ($message instanceof Message && 'OUT' === $message->getDirection() && null !== $message->getId()) {
                $replies[] = $message->getId();
            }
        }
        if ([] === $replies) {
            return [];
        }

        $calls = [];
        foreach ($this->steps->toolCallsOfReplies($replies, ChatRunDelivery::META, ChatRunEvents::TOOL_RESULT) as $call) {
            $calls[$call['message']][] = $call;
        }

        $notes = [];
        foreach ($calls as $messageId => $ofReply) {
            $note = self::note($ofReply);
            if (null !== $note) {
                $notes[$messageId] = $note;
            }
        }

        return $notes;
    }

    /**
     * @param list<array{message: int, tool: string, failed: bool, args: string}> $calls
     */
    private static function note(array $calls): ?string
    {
        $parts = [];
        $searches = [];
        foreach ($calls as $call) {
            $tool = $call['tool'];
            if (1 !== preg_match('/^[a-z0-9_]{1,64}$/', $tool)) {
                continue;
            }
            $failed = $call['failed'];
            $parts[$tool][$failed ? 'failed' : 'ok'] = ($parts[$tool][$failed ? 'failed' : 'ok'] ?? 0) + 1;

            $query = 'web_search' === $tool && !$failed ? self::query($call['args']) : null;
            if (null !== $query) {
                $searches[] = '"'.$query.'"';
            }
        }
        if ([] === $parts) {
            return null;
        }

        $used = [];
        foreach ($parts as $tool => $counts) {
            $text = $tool.' '.(($counts['ok'] ?? 0) + ($counts['failed'] ?? 0)).'×';
            if (isset($counts['failed'])) {
                $text .= ' ('.$counts['failed'].' failed)';
            }
            $used[] = $text;
        }

        $note = '(For reference, not part of your reply: to write the reply above you called these tools: '.implode(', ', $used).'.';
        if ([] !== $searches) {
            $note .= ' Web searches: '.implode(', ', array_values(array_unique($searches))).'.';
        }

        if (isset($parts['web_search']) || isset($parts['web_fetch'])) {
            $note .= ' Links in that reply come from those results.';
        }

        return $note.')';
    }

    private static function query(string $args): ?string
    {
        $decoded = json_decode($args, true);
        $query = is_array($decoded) ? ($decoded['query'] ?? null) : null;
        if (!is_string($query)) {
            return null;
        }
        $query = trim((string) preg_replace('/[\s"\p{C}]+/u', ' ', $query));
        if ('' === $query) {
            return null;
        }

        return mb_strlen($query) > self::QUERY_CHARS ? mb_substr($query, 0, self::QUERY_CHARS).'…' : $query;
    }
}
