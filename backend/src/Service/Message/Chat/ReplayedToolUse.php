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
 * the search it made. A call the person did not approve is named as one that
 * did not run, or the model says the mail went out; one that broke off is not
 * named as failed, or the model sends the mail again. The note is built from
 * the run's kept steps, so it is the same on every turn and the prompt cache
 * still hits.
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
     * @param list<array{message: int, tool: string, failed: bool, declined: bool, unknown: bool, args: string}> $calls
     */
    private static function note(array $calls): ?string
    {
        $parts = [];
        $searches = [];
        $web = false;
        foreach ($calls as $call) {
            $tool = $call['tool'];
            if (1 !== preg_match('/^[a-z0-9_]{1,64}$/', $tool)) {
                continue;
            }
            $outcome = match (true) {
                $call['declined'] => 'declined',
                $call['unknown'] => 'unknown',
                $call['failed'] => 'failed',
                default => 'ok',
            };
            $parts[$tool][$outcome] = ($parts[$tool][$outcome] ?? 0) + 1;
            // Only a web call that worked gave results a link can come from.
            $web = $web || ('ok' === $outcome && \in_array($tool, ['web_search', 'web_fetch'], true));

            $query = 'web_search' === $tool && 'ok' === $outcome ? self::query($call['args']) : null;
            if (null !== $query) {
                $searches[] = '"'.$query.'"';
            }
        }
        if ([] === $parts) {
            return null;
        }

        $used = [];
        foreach ($parts as $tool => $counts) {
            $apart = [];
            if (isset($counts['failed'])) {
                $apart[] = $counts['failed'].' failed';
            }
            if (isset($counts['unknown'])) {
                $apart[] = $counts['unknown'].' broke off, nobody knows whether it was carried out';
            }
            if (isset($counts['declined'])) {
                $apart[] = $counts['declined'].' not approved by the person and not run';
            }
            $used[] = $tool.' '.array_sum($counts).'×'.([] === $apart ? '' : ' ('.implode(', ', $apart).')');
        }

        $note = '(For reference, not part of your reply: to write the reply above you called these tools: '.implode(', ', $used).'.';
        if ([] !== $searches) {
            $note .= ' Web searches: '.implode(', ', array_values(array_unique($searches))).'.';
        }

        if ($web) {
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
