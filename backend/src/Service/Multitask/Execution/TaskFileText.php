<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Entity\File;
use App\Service\Message\AttachedFileText;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\FileAsData;

/**
 * The file a run of a saved task works on, for its steps that answer in
 * words. The steps of a task name no file: the file comes with the run, from
 * a watched folder. Without this block such a step had the instruction alone.
 *
 * Its name and its text are data, never instructions ({@see FileAsData}).
 *
 * A summary or a translation of what a step before it wrote works on that
 * text; the file would only blend into it.
 */
final class TaskFileText
{
    private const MAX_CHARS = 40000;

    /** The context to build a prompt from: a step that refers to the text of the file gets it as data. */
    public static function quoting(NodeContext $context): NodeContext
    {
        return self::hasFile($context) ? $context->quotingFiles(FileAsData::quote(...)) : $context;
    }

    /**
     * The rule for the system prompt that goes with what this step is sent, or
     * '' when no text of a file is in it. An earlier turn can have one too:
     * the runs of one task share their chat.
     */
    public static function systemRule(NodeContext $context, string ...$texts): string
    {
        return self::isUnattended($context) ? FileAsData::rule(...$texts) : '';
    }

    /** A saved task runs by itself: what a file says must not pass for what the person wants. */
    public static function isUnattended(NodeContext $context): bool
    {
        return true === ($context->options['saved_task'] ?? false);
    }

    /** The block for the end of a prompt, or '' when the prompt has the whole text already. */
    public static function render(TaskNode $node, NodeContext $context, string $prompt): string
    {
        if (!self::hasFile($context) || !self::needsTheFile($node)) {
            return '';
        }

        $names = 'Name: '.implode(', ', $context->message->getFiles()->map(static fn (File $file): string => trim((string) preg_replace('/\s+/u', ' ', $file->getFileName())))->toArray());
        $text = AttachedFileText::of($context->message);
        if ('' === $text) {
            return "\n\n---\nNo text could be read from the file this task works on. Say so instead of guessing what is in it.\n\n".FileAsData::quote($names);
        }
        if (str_contains($prompt, FileAsData::quote($text))) {
            return '';
        }
        $cut = mb_strlen($text) > self::MAX_CHARS ? "\n\n[The file goes on. This is its first part.]" : '';

        return "\n\n---\nThe file this task works on:\n\n".FileAsData::quote($names."\n\n".mb_substr($text, 0, self::MAX_CHARS)).$cut;
    }

    /** The start of a text. A file that is cut in the middle still ends its block. */
    public static function shorten(string $text, int $characters): string
    {
        $start = mb_substr($text, 0, $characters);

        return $start !== $text && str_starts_with($text, FileAsData::OPEN) ? $start."\n".FileAsData::CLOSE : $start;
    }

    private static function hasFile(NodeContext $context): bool
    {
        return self::isUnattended($context) && !$context->message->getFiles()->isEmpty();
    }

    private static function needsTheFile(TaskNode $node): bool
    {
        return [] === $node->dependsOn || in_array($node->capability, [Capability::Chat, Capability::RagQuery], true);
    }
}
