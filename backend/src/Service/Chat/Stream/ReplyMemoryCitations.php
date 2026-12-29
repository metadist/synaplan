<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\Entity\Message;
use App\Entity\MessageMeta;
use App\Service\Knowledge\CitationTags;
use App\Service\Memory\LoadedMemoriesNote;
use App\Service\Memory\MemoryCitationFilter;
use App\Service\Message\AiResponseSanitizer;

/**
 * What a web chat reply keeps of the memories of its turn when it is stored
 * (#3527).
 *
 * The reply notes which memories its turn had in the prompt, each with the
 * time of its last change as the turn read it. It may state what one of
 * them said without citing it, and once that memory is deleted
 * {@see \App\Service\Digest\GoneMemoryQuotes} keeps the reply out of
 * other chats. The time shows a memory that was changed while the reply was
 * written: the reply then states the value from before.
 *
 * A `[Memory:ID]` citation of a memory the account no longer has is taken
 * out. The reply still states what that memory said, and without the
 * citation nothing shows that later. So the reply is marked: the digest job
 * and the tail of another chat pass it by, as they would for the citation.
 * Only a citation the person was shown counts. One in the model's
 * scratchpad is taken out too, and leaves the reply unmarked.
 *
 * A widget visitor and a guest write as an account that is not theirs, and
 * a turn with memories switched off read none. For those no memory is
 * looked up, not even to see whether one exists: the reply stays as it is.
 */
final readonly class ReplyMemoryCitations
{
    public function __construct(
        private ?MemoryCitationFilter $filter = null,
    ) {
    }

    /**
     * @param Message              $reply    the reply that will hold the text
     * @param Message              $question the message it answers
     * @param array<string, mixed> $metadata the reply metadata; `memories` is what the turn loaded
     */
    public function settle(Message $reply, string $text, StreamTurnRequest $turn, Message $question, array $metadata): string
    {
        if (!self::readMemories($turn)) {
            return $text;
        }

        $loaded = is_array($metadata['memories'] ?? null) ? $metadata['memories'] : [];
        $note = LoadedMemoriesNote::write($loaded);
        if ('' !== $note) {
            $reply->setMeta(MessageMeta::KEY_MEMORIES_LOADED, $note);
        }
        if (null === $this->filter) {
            return $text;
        }

        $kept = $this->filter->dropGone($text, $question, $loaded);
        if ($kept !== $text && self::shown($kept) !== self::shown($text)) {
            $reply->setMeta(MessageMeta::KEY_MEMORY_SUPERSEDED, '1');
        }

        return $kept;
    }

    /**
     * The memories a reply cites where the person reads it.
     *
     * @return list<string>
     */
    private static function shown(string $text): array
    {
        return CitationTags::memoryIds(AiResponseSanitizer::stripForDisplay($text));
    }

    /** The same turns {@see StreamTurnPreparer} sends on with `disable_memories`, and the person's own switch. */
    private static function readMemories(StreamTurnRequest $turn): bool
    {
        return !$turn->caller->isWidget()
            && !$turn->caller->isGuest()
            && !$turn->options->savedContext->disableMemories
            && $turn->caller->user->isMemoriesEnabled();
    }
}
