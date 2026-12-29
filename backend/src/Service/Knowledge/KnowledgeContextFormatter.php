<?php

declare(strict_types=1);

namespace App\Service\Knowledge;

use App\Service\SelfAware\Docs\PlatformDocsHits;

/**
 * Shared wording for RAG / memory context blocks injected into prompts.
 *
 * Extracted so ChatHandler, ChatRunner, and the Messages gateway context
 * injector stay byte-compatible for the user-visible rules (especially
 * `[Memory:ID]` citation).
 */
final class KnowledgeContextFormatter
{
    /** Row key: the source is the whole text of its file. */
    public const WHOLE_FILE = 'whole_file';

    /** Row key: the source is one piece of a file that is given in pieces. */
    public const FILE_PART = 'file_part';

    public const WHOLE_FILE_RULE = 'A source marked "the whole file" holds every line of that file once. Count, add up and list from it line by line.';
    public const FILE_PART_RULE = 'A source marked "a part of the file" is not the whole file. Do not count, add up or list everything in that file from its parts: say that you only see parts of it, and give what the parts show.';

    /**
     * The memory list is what the person holds now. An earlier answer in the
     * thread, another chat or a digest may still carry the value from before
     * an edit, and without this rule the model cannot tell which is current
     * (#3527).
     *
     * Inside the conversation the newer of the two counts, and the model
     * cannot see when a message was written. So a memory that was changed
     * since the conversation began says where that change falls
     * ({@see placeInConversation()}). A memory is updated only after a turn,
     * and never in an incognito chat: what the user corrected a turn ago may
     * not be in it yet, and the message being answered never is.
     *
     * The messages API gets its history from the client, without times: a
     * memory carries no mark there, and the rule claims nothing about when
     * it changed.
     */
    public const MEMORIES_ARE_CURRENT_RULE = 'These memories are the user\'s current, confirmed state. A quoted older conversation that says something else is outdated: answer from the memory. Inside this conversation the newer of the two counts. A memory marked "'.self::NEWER_THAN_CONVERSATION.'" was changed after everything above: it replaces all that this conversation said before the message you are answering now, also what the user said themself. A memory marked "newer than everything said here before the user\'s last message" (or last 2, 3, ... messages) replaces what was said before those last messages, also by the user; only those last messages are newer than it. For a memory without a mark, what the user tells you in this conversation is newer. The message you are answering now is newer than any memory.';

    private const NEWER_THAN_CONVERSATION = 'newer than everything said here so far';
    private const NEWER_UP_TO_LAST_MESSAGE = 'newer than everything said here before the user\'s last message';
    private const NEWER_UP_TO_LAST_MESSAGES = 'newer than everything said here before the user\'s last %d messages';

    /**
     * Older turns the prompt holds only as a summary cannot be placed one by
     * one. A memory that changed since the conversation began wins over the
     * summary as a whole.
     *
     * The other direction is not a rule here: a correction that survives
     * only in the summary loses to a memory that is older than the
     * conversation, with or without a sentence about it (checked against
     * the model, and the same on the block as it was before #3527).
     */
    public const SUMMARY_IS_OLDER_RULE = 'A marked memory also replaces what the "Summary of earlier conversation" says.';

    /** The same rule, seen from a block of older messages. */
    public const OLDER_MESSAGES_RULE = 'They show what was said on that date, not what holds now. Where they differ from the user\'s memories, the memories are current.';

    /**
     * @param list<array<string, mixed>> $ragResults
     */
    public function formatRagContext(array $ragResults): string
    {
        if ([] === $ragResults) {
            return '';
        }

        // Same order as citationRefs(), so [1] is Source 1.
        $ragResults = $this->sortedForCitation($ragResults);

        $ragContext = "\n\n## Knowledge Base Context (relevant to your task):\n";
        foreach ($ragResults as $idx => $result) {
            $label = trim((string) ($result['file_name'] ?? ''));
            $owner = trim((string) ($result['owner_name'] ?? ''));
            if (!empty($result['shared']) && '' !== $owner) {
                $label = '' !== $label ? $label.' ('.$owner.')' : $owner;
            }
            $label = trim($label.' '.self::extent($result));
            $prefix = '' !== $label ? $label."\n" : '';
            $ragContext .= sprintf(
                "[Source %d] %s%s\n",
                $idx + 1,
                $prefix,
                trim((string) ($result['chunk_text'] ?? '')),
            );
        }
        $ragContext .= "\nUse this context to provide accurate and specific answers.\n";
        $ragContext .= "Cite a source as [1], [2], matching the Source numbers above. Only cite numbers from this list.\n";
        foreach ([self::WHOLE_FILE => self::WHOLE_FILE_RULE, self::FILE_PART => self::FILE_PART_RULE] as $mark => $rule) {
            if ([] !== array_filter($ragResults, static fn (array $row): bool => !empty($row[$mark]))) {
                $ragContext .= $rule."\n";
            }
        }

        return $ragContext;
    }

    /**
     * What a marked source is of its file: all of it, or one piece.
     *
     * @param array<string, mixed> $result
     */
    private static function extent(array $result): string
    {
        return match (true) {
            !empty($result[self::WHOLE_FILE]) => '(the whole file)',
            !empty($result[self::FILE_PART]) => '(a part of the file)',
            default => '',
        };
    }

    /**
     * Identifiers for the sources row. The passage text stays in the vector
     * store and is loaded when the person opens a source.
     *
     * Order matches {@see formatRagContext()} so [1] is Source 1.
     *
     * @param list<array<string, mixed>> $ragResults
     *
     * @return list<array{n: int, chunkId: string, fileId: int, fileName: string, groupKey: string, score: float|null, startLine: int, endLine: int}>
     */
    public function citationRefs(array $ragResults): array
    {
        $rows = $this->sortedForCitation($ragResults);
        $refs = [];
        $n = 0;
        foreach ($rows as $row) {
            ++$n;
            $score = $row['score'] ?? null;
            $refs[] = [
                'n' => $n,
                'chunkId' => isset($row['chunk_id']) ? (string) $row['chunk_id'] : '',
                'fileId' => (int) ($row['file_id'] ?? 0),
                'fileName' => trim((string) ($row['file_name'] ?? '')),
                'groupKey' => trim((string) ($row['group_key'] ?? '')),
                'score' => is_numeric($score) ? round((float) $score, 4) : null,
                'startLine' => (int) ($row['start_line'] ?? 0),
                'endLine' => (int) ($row['end_line'] ?? 0),
            ];
        }

        return $refs;
    }

    /**
     * @param list<array<string, mixed>> $ragResults
     *
     * @return list<array<string, mixed>>
     */
    private function sortedForCitation(array $ragResults): array
    {
        $hasIds = true;
        foreach ($ragResults as $row) {
            if (!isset($row['id']) && !isset($row['chunk_id'])) {
                $hasIds = false;
                break;
            }
        }
        if ($hasIds) {
            usort($ragResults, static function (array $a, array $b): int {
                $idA = $a['id'] ?? $a['chunk_id'];
                $idB = $b['id'] ?? $b['chunk_id'];

                return $idA <=> $idB;
            });
        }

        return $ragResults;
    }

    /**
     * Where a memory's last change falls among the earlier messages of the
     * conversation: after all of them, or before the user's last few. A
     * memory that is older than all of them gets no mark, and so does one
     * in a turn that has no earlier messages.
     *
     * A message of the same second counts as older than the change: a memory
     * is written after the message it was taken from.
     *
     * Turns the prompt holds only as a summary count as said when that part
     * began: a memory that changed since then is marked, and the mark counts
     * the user's replayed messages after the change.
     *
     * @param list<array{at: int, user: bool}> $earlier
     */
    private static function placeInConversation(int $changedAt, array $earlier, int $summarizedSince): string
    {
        if ($changedAt <= 0) {
            return '';
        }

        $saidBefore = $summarizedSince > 0 && $summarizedSince <= $changedAt;
        $userSaidAfter = 0;
        foreach ($earlier as $said) {
            if ($said['at'] <= $changedAt) {
                $saidBefore = true;
            } elseif ($said['user']) {
                ++$userSaidAfter;
            }
        }
        if (!$saidBefore) {
            return '';
        }

        return ' | '.match ($userSaidAfter) {
            0 => self::NEWER_THAN_CONVERSATION,
            1 => self::NEWER_UP_TO_LAST_MESSAGE,
            default => sprintf(self::NEWER_UP_TO_LAST_MESSAGES, $userSaidAfter),
        };
    }

    /**
     * @param list<array<string, mixed>>       $memories
     * @param list<array{at: int, user: bool}> $earlier         the earlier messages of this conversation the prompt replays: when each was written, and whether the user wrote it
     * @param int                              $summarizedSince when the part of this conversation began that the prompt holds as a summary; 0 when it holds none
     */
    public function formatMemoriesContext(array $memories, array $earlier = [], int $summarizedSince = 0): string
    {
        if ([] === $memories) {
            return '';
        }

        usort($memories, static fn (array $a, array $b): int => ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0)));

        $memoriesContext = "\n\n## User Memories (relevant to this conversation):\n";
        $marked = false;
        foreach ($memories as $memory) {
            $updated = (int) ($memory['updated'] ?? 0);
            $place = self::placeInConversation($updated, $earlier, $summarizedSince);
            $marked = $marked || '' !== $place;
            $memoriesContext .= sprintf(
                "[ID: %d%s%s] %s: %s\n",
                (int) $memory['id'],
                $updated > 0 ? ' | updated '.gmdate('Y-m-d', $updated) : '',
                $place,
                (string) $memory['key'],
                (string) $memory['value'],
            );
        }
        $memoriesContext .= "\n".self::MEMORIES_ARE_CURRENT_RULE."\n";
        if ($marked && $summarizedSince > 0) {
            $memoriesContext .= self::SUMMARY_IS_OLDER_RULE."\n";
        }
        $memoriesContext .= "Only use memories that are directly relevant to the user's current question. Ignore memories that are not clearly related.\n";
        $memoriesContext .= "REFERENCES: Use [Memory:ID] (clickable). Rules:\n";
        $memoriesContext .= "- ONE ID per bracket. Good: [Memory:42] and [Memory:15]. Bad: [Memory:42, 15].\n";
        $memoriesContext .= "- Only use IDs from the list above. Never invent IDs.\n";

        return $memoriesContext;
    }

    public function formatPlatformDocsContext(PlatformDocsHits $hits): string
    {
        if ($hits->isEmpty()) {
            return '';
        }

        $block = "\n\n## Synaplan documentation (relevant to this question):\n";
        foreach ($hits->hits as $hit) {
            $block .= sprintf(
                "[Doc:%s] %s — %s\n",
                $hit->slug,
                $hit->title,
                trim($hit->text),
            );
        }
        $block .= "\nUse only what is written above for how-to and feature questions. REFERENCES: cite the page you used as [Doc:slug] (clickable). Rules:\n";
        $block .= "- ONE slug per bracket. Good: [Doc:channels] and [Doc:widget]. Bad: [Doc:channels, widget].\n";
        $block .= "- Only slugs from the list above. Never invent slugs or URLs.\n";
        $block .= "- If the documentation does not answer the question, say so and refer the user to the documentation site instead of guessing.\n";

        return $block;
    }

    /**
     * Digest block: references to key messages from OLDER conversations found
     * via the deep-memory index, with optional verbatim excerpts for the top
     * hits. Hard-capped at `$maxChars` — excerpts are dropped (whole, never
     * mid-cut) before digest lines are.
     *
     * @param list<array{message_id: int, chat_id: int, title: string, channel: string, source_date: int, excerpt: string|null}> $digests
     */
    public function formatDigestContext(array $digests, int $maxChars = 4000): string
    {
        if ([] === $digests) {
            return '';
        }

        $header = "\n\n## Older conversations (references to past messages):\n";
        $footer = "\nThese are the user's own past messages, found by relevance. Use them when the current question refers to something from an earlier conversation.\n";
        $footer .= self::OLDER_MESSAGES_RULE."\n";
        $footer .= "REFERENCES: cite as [Message:ID] (clickable). Rules:\n";
        $footer .= "- ONE ID per bracket. Good: [Message:1234]. Bad: [Message:1234, 1235].\n";
        $footer .= "- Only use IDs from the list above. Never invent IDs.\n";

        return $this->formatMessageReferenceBlock($digests, $header, $footer, $maxChars);
    }

    /**
     * Immediate tail of another chat — same [Message:ID] citation rules as digests.
     *
     * @param list<array{message_id: int, chat_id: int, title: string, channel: string, source_date: int, excerpt: string|null}> $messages
     */
    public function formatOtherChatTail(array $messages, int $maxChars = 4000): string
    {
        if ([] === $messages) {
            return '';
        }

        $header = "\n\n## Recent messages from another conversation:\n";
        $footer = "\nThese are the user's most recent messages from another chat. Use them when the current question continues that conversation.\n";
        $footer .= self::OLDER_MESSAGES_RULE."\n";
        $footer .= "REFERENCES: cite as [Message:ID] (clickable). Rules:\n";
        $footer .= "- ONE ID per bracket. Good: [Message:1234]. Bad: [Message:1234, 1235].\n";
        $footer .= "- Only use IDs from the list above. Never invent IDs.\n";

        return $this->formatMessageReferenceBlock($messages, $header, $footer, $maxChars);
    }

    /**
     * The line header is the only id a quoted message carries into the
     * prompt: citations inside its title or excerpt are left out, so the
     * model has no id of an older answer to copy.
     *
     * @param list<array{message_id: int, chat_id: int, title: string, channel: string, source_date: int, excerpt: string|null}> $items
     */
    private function formatMessageReferenceBlock(array $items, string $header, string $footer, int $maxChars): string
    {
        $budget = $maxChars - mb_strlen($header) - mb_strlen($footer);

        $lines = [];
        foreach ($items as $item) {
            $line = sprintf(
                "[Msg: %d | %s | %s] %s\n",
                $item['message_id'],
                $item['source_date'] > 0 ? gmdate('Y-m-d', $item['source_date']) : 'unknown date',
                '' !== $item['channel'] ? $item['channel'] : 'chat',
                CitationTags::strip($item['title']),
            );

            if (mb_strlen($line) > $budget) {
                break;
            }
            $budget -= mb_strlen($line);
            $lines[$item['message_id']] = $line;
        }

        if ([] === $lines) {
            return '';
        }

        foreach ($items as $item) {
            $excerpt = $item['excerpt'] ?? null;
            if (null === $excerpt || '' === $excerpt || !isset($lines[$item['message_id']])) {
                continue;
            }

            $excerpt = trim(CitationTags::strip($excerpt));
            if ('' === $excerpt) {
                continue;
            }

            $quoted = '> '.str_replace("\n", "\n> ", $excerpt)."\n";
            if (mb_strlen($quoted) > $budget) {
                continue;
            }
            $budget -= mb_strlen($quoted);
            $lines[$item['message_id']] .= $quoted;
        }

        return $header.implode('', $lines).$footer;
    }

    /**
     * Combine RAG + memories and clamp to a hard character budget.
     */
    public function combineAndClamp(string $rag, string $memories, int $maxChars = 8000): string
    {
        $combined = $rag.$memories;
        if ($maxChars <= 0 || mb_strlen($combined) <= $maxChars) {
            return $combined;
        }

        return mb_substr($combined, 0, $maxChars)."\n…";
    }
}
