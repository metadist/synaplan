<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Entity\File;
use App\Service\Message\AttachedFileText;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Prompt\TurnContextBlock;

/**
 * The file a run of a saved task works on, for its steps that answer in
 * words. The steps of a task name no file: the file comes with the run, from
 * a watched folder. Without this block such a step had the instruction alone.
 *
 * A summary or a translation of what a step before it wrote works on that
 * text; the file would only blend into it.
 */
final class TaskFileText
{
    private const MAX_CHARS = 40000;

    public static function render(TaskNode $node, NodeContext $context, string $prompt): string
    {
        $files = $context->message->getFiles();
        if (true !== ($context->options['saved_task'] ?? false) || $files->isEmpty()) {
            return '';
        }
        if ([] !== $node->dependsOn && !in_array($node->capability, [Capability::Chat, Capability::RagQuery], true)) {
            return '';
        }

        $names = implode(', ', $files->map(static fn (File $file): string => $file->getFileName())->toArray());
        $text = AttachedFileText::of($context->message);
        if ('' === $text) {
            return "\n\n---\n".TurnContextBlock::escape('No text could be read from the file this task works on ('.$names.'). Say so instead of guessing what is in it.');
        }
        if (str_contains($prompt, $text)) {
            return '';
        }
        $cut = mb_strlen($text) > self::MAX_CHARS ? "\n\n[The file goes on. This is its first part.]" : '';

        return "\n\n---\n".TurnContextBlock::escape("The file this task works on ($names):\n\n".mb_substr($text, 0, self::MAX_CHARS)).$cut;
    }
}
