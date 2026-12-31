<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Service\Multitask\Plan\TaskNode;

/**
 * What a step that answers in words is sent: its instruction, the file its
 * task works on, what the steps before it made, and the earlier turns of the
 * chat. Whatever the plan wired, every upstream output reaches the model.
 */
final readonly class StepPrompt
{
    /**
     * @param list<array{role: string, content: string}> $turns    the earlier turns of the chat
     * @param list<string>                               $appended steps whose output the plan did not hand over
     */
    private function __construct(
        public string $text,
        public string $systemRule,
        public array $turns,
        public array $appended,
    ) {
    }

    public static function of(TaskNode $node, NodeContext $context): self
    {
        $context = TaskFileText::quoting($context);
        $inputs = $context->resolveInputs($node);
        $instruction = self::text($inputs['text'] ?? null) ?? (string) $context->message->getText();
        $handover = UpstreamHandover::missing($node, $context, $instruction, $inputs);
        $prompt = $instruction
            .TaskFileText::render($node, $context, $instruction.UpstreamHandover::renderBlocks($handover))
            .UpstreamHandover::render($handover, $node, $context, $instruction);

        $turns = StepConversation::forStep($node, $context);

        return new self($prompt, TaskFileText::systemRule($context, $prompt, ...array_column($turns, 'content')), $turns, UpstreamHandover::labels($handover));
    }

    /** One text, or several upstream texts joined; null when the input is neither. */
    public static function text(mixed $input): ?string
    {
        if (is_array($input)) {
            $parts = array_filter($input, 'is_string');

            return [] === $parts ? null : implode("\n\n", $parts);
        }

        return is_string($input) ? $input : null;
    }
}
