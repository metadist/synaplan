<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\AI\Stream\VisibleAnswer;
use App\Entity\Message;
use App\Service\Message\Chat\ConversationHistoryRenderer;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\FileAsData;
use App\Service\Prompt\TurnContextBlock;

/**
 * The earlier turns of the chat, for a step of a plan that answers in words
 * (`chat`, `rag_query`).
 *
 * The planner reads the thread, but it sees each earlier answer cut to 200
 * characters, so it cannot copy a summary into the step it plans. A follow-up
 * such as "put this summary into my Dropbox" then reached the answering step
 * as a bare instruction; the model said there was no text to work with, and
 * that sentence became the file. The step now reads the turns the single
 * chat replays, by the same rules: failed turns and empty answers are left
 * out, an answer is replayed without its reasoning block, and the text of a
 * file uploaded earlier rides along with its turn.
 */
final class StepConversation
{
    /** The single chat's cut for the file text of an earlier turn. */
    private const FILE_TEXT_CHARS = 10000;

    /**
     * The turns for this step. A summary or a translation works on the text
     * it was given; earlier turns would only blend into it.
     *
     * @return list<array{role: string, content: string}>
     */
    public static function forStep(TaskNode $node, NodeContext $context): array
    {
        if (!in_array($node->capability, [Capability::Chat, Capability::RagQuery], true)) {
            return [];
        }

        return self::turns($context->thread, $context->message, TaskFileText::isUnattended($context));
    }

    /**
     * @param array<int, Message|array{role: string, content: string}> $thread      oldest first
     * @param bool                                                     $filesAsData nobody watches the run, so the files of earlier runs are data as well
     *
     * @return list<array{role: string, content: string}>
     */
    public static function turns(array $thread, Message $current, bool $filesAsData = false): array
    {
        $turns = [];
        foreach ($thread as $message) {
            $turn = $message instanceof Message ? self::turn($message, $current, $filesAsData) : self::snapshot($message);
            if (null !== $turn) {
                $turns[] = $turn;
            }
        }

        return $turns;
    }

    /**
     * @return array{role: string, content: string}|null
     */
    private static function turn(Message $message, Message $current, bool $filesAsData): ?array
    {
        // Unsaved incognito messages all have a null id: only the same
        // object, or the same stored id, is the current message.
        if ($message === $current || (null !== $message->getId() && $message->getId() === $current->getId())) {
            return null;
        }
        if (Message::FAILED_TOPIC === $message->getTopic()) {
            return null;
        }

        $role = 'IN' === $message->getDirection() ? 'user' : 'assistant';
        $content = ConversationHistoryRenderer::replay($message);
        $files = $message->getAllFilesText();
        if ('' !== $files) {
            $label = 'user' === $role ? 'User provided file text:' : 'Current content of the file you previously generated:';
            $files = mb_substr($files, 0, self::FILE_TEXT_CHARS);
            $content .= "\n\n---\n".$label."\n\n".($filesAsData ? FileAsData::quote($files) : TurnContextBlock::escape($files));
        }

        return 'assistant' === $role && '' === trim($content) ? null : ['role' => $role, 'content' => $content];
    }

    /**
     * A media step runs in a subprocess and gets the thread as plain turns.
     *
     * @param array<mixed> $snapshot
     *
     * @return array{role: string, content: string}|null
     */
    private static function snapshot(array $snapshot): ?array
    {
        $role = $snapshot['role'] ?? null;
        $content = $snapshot['content'] ?? null;
        if (!in_array($role, ['user', 'assistant'], true) || !is_string($content) || '' === trim($content)) {
            return null;
        }

        $content = TurnContextBlock::escape($content);

        return ['role' => $role, 'content' => 'assistant' === $role ? VisibleAnswer::withoutReasoning($content) : $content];
    }
}
