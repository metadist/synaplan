<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Runner;

use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\TaskRunner;
use App\Service\Multitask\Execution\UpstreamHandover;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Multitask\Skill\SkillDescriptor;

/**
 * `compose_reply` runner — the terminal assembly node. Gathers the reply text
 * and the file attachments referenced from upstream nodes into the node result;
 * the ResultAssembler then surfaces it as the user-facing reply. No model call.
 *
 * Inputs:
 *   - `text`        : string (typically "$nX.text")
 *   - `attachments` : list of file descriptors (typically ["$nX.file", ...])
 */
final readonly class ComposeReplyRunner implements TaskRunner
{
    public function supportedCapabilities(): array
    {
        return [Capability::ComposeReply];
    }

    /**
     * @return list<SkillDescriptor>
     */
    public function describe(): array
    {
        return [
            new SkillDescriptor(Capability::ComposeReply, 'Assemble final reply: text + N file attachments from other nodes.'),
        ];
    }

    public function run(TaskNode $node, NodeContext $context): NodeResult
    {
        $inputs = $context->resolveInputs($node);

        $text = $inputs['text'] ?? '';
        if (is_array($text)) {
            $text = implode("\n\n", array_filter($text, 'is_string'));
        }
        $text = is_string($text) ? $text : '';
        // A step that failed with a sentence of its own is shown as that
        // sentence. Every other reportable failure keeps its labelled block.
        $text = UpstreamHandover::withExplainedFailures($node, $context, $text);
        // No model call here. Append only reportable failures. The full
        // handover also lists successful steps and file references, and those
        // would leak raw paths into a reply that already copied `$nX.text`.
        $failures = array_filter(
            UpstreamHandover::missing($node, $context, $text, $inputs),
            static fn (string $label): bool => str_ends_with($label, ' · FAILED'),
            ARRAY_FILTER_USE_KEY,
        );
        $text .= UpstreamHandover::renderBlocks($failures);

        $files = [];
        foreach ($this->flatten($inputs['attachments'] ?? []) as $candidate) {
            if (is_array($candidate) && isset($candidate['path'])) {
                $files[] = $candidate;
            }
        }

        return NodeResult::ok('' === $text ? null : $text, $files);
    }

    /**
     * Flatten one level of nested arrays so both `["$n3.file"]` (each resolving
     * to a descriptor) and a pre-resolved list of descriptors work.
     *
     * @return list<mixed>
     */
    private function flatten(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_array($item) && !isset($item['path'])) {
                foreach ($item as $sub) {
                    $out[] = $sub;
                }
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }
}
