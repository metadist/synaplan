<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;

/**
 * Guarantees that a text node sees the output of the steps it depends on.
 *
 * The planner is supposed to splice upstream output into the answering node's
 * prompt (`"… based on:\n$n1.text"`). When it forgets, references the wrong
 * field, or parks the data under another input key (`"context": "$n1.text"`),
 * the answering model receives only the instruction, truthfully reports that
 * no data was provided — and the tool call that DID succeed is wasted. This
 * was reported against connected MCP systems ("tool returned a result, the
 * answer says no results were provided").
 *
 * {@see missing()} returns the text of every successful dependency that the
 * resolved prompt does not already carry verbatim; {@see render()} formats
 * those as a clearly labelled block the runner appends to the user message.
 * A correctly wired plan yields nothing — the data is already in the prompt —
 * so well-formed plans are untouched.
 *
 * A step that made a file says only that it did ("Document created …"). An
 * answer that depends on it also gets the text the file was made from, or it
 * tells the person that nothing was attached (extraction → document → answer).
 */
final class UpstreamHandover
{
    /** Per-step cap, mirrors the data-node output caps (url_fetch / mcp_fetch). */
    private const MAX_CHARS_PER_STEP = 12000;

    /** Steps whose text is only a status line about the file they made. */
    private const FILE_MAKERS = [Capability::DocumentGeneration, Capability::DocumentExport, Capability::DocumentCombine];

    /**
     * Upstream text the prompt does not contain yet, in `depends_on` order,
     * plus any extra `inputs` entry whose raw value references a node (the
     * "data under another key" shape).
     *
     * @param array<string, mixed> $resolvedInputs output of NodeContext::resolveInputs()
     *
     * @return array<string, string> label => text
     */
    public static function missing(TaskNode $node, NodeContext $context, string $resolvedText, array $resolvedInputs = []): array
    {
        $missing = [];

        foreach ($node->dependsOn as $dep) {
            $result = $context->getResult($dep);
            if (null === $result) {
                continue;
            }
            if ($result->isReportableFailure()) {
                $error = trim((string) $result->error);
                // `$nX.text` on a failed step is empty, so the verbatim check
                // cannot see it. Skip only when the prompt already quotes the
                // error itself (the chat step explained it; compose copies that).
                if ('' === $error || str_contains($resolvedText, $error)) {
                    continue;
                }
                $missing[self::label($dep, $result).' · FAILED'] = $error;
                continue;
            }
            if (!$result->isSuccessful()) {
                continue;
            }
            $text = trim((string) $result->text);
            if ('' === $text || str_contains($resolvedText, $text)) {
                continue;
            }
            $missing[self::label($dep, $result)] = $text;
        }

        foreach (self::sourcesOfMadeFiles($node, $context) as $source => $result) {
            $text = trim((string) $result->text);
            if (str_contains($resolvedText, $text)) {
                continue;
            }
            foreach ($missing as $already) {
                if (str_contains($already, $text)) {
                    continue 2;
                }
            }
            $missing[self::label($source, $result)] = $text;
        }

        foreach ($node->inputs as $key => $raw) {
            if ('text' === $key || 'prompt' === $key || !self::rawReferencesANode($raw)) {
                continue;
            }
            $value = $resolvedInputs[$key] ?? null;
            $text = self::flatten($value);
            if ('' === $text || str_contains($resolvedText, $text)) {
                continue;
            }
            foreach ($missing as $already) {
                if (str_contains($text, $already)) {
                    // Same data, already listed under its node — do not repeat it.
                    continue 2;
                }
            }
            $missing[(string) $key] = $text;
        }

        return $missing;
    }

    /**
     * The text steps a file this node depends on was made from, through
     * further file steps. A step that made files itself (a folder read) is
     * left out: its text is a status line, too. A document step that made no
     * file (it refused) hands on only its own sentence.
     *
     * @return array<string, NodeResult> step id => result
     */
    private static function sourcesOfMadeFiles(TaskNode $node, NodeContext $context): array
    {
        $seen = array_fill_keys([$node->id, ...$node->dependsOn], true);
        $queue = [];
        foreach ($node->dependsOn as $dep) {
            if (self::madeAFile($dep, $context)) {
                $queue[] = $dep;
            }
        }

        $sources = [];
        while ([] !== $queue) {
            foreach ($context->planNode(array_shift($queue))->dependsOn ?? [] as $source) {
                if (isset($seen[$source])) {
                    continue;
                }
                $seen[$source] = true;
                if (self::madeAFile($source, $context)) {
                    $queue[] = $source;
                    continue;
                }
                $result = $context->getResult($source);
                if (null !== $result && $result->isSuccessful() && [] === $result->files && '' !== trim((string) $result->text)) {
                    $sources[$source] = $result;
                }
            }
        }

        return $sources;
    }

    private static function madeAFile(string $nodeId, NodeContext $context): bool
    {
        $step = $context->planNode($nodeId);
        $result = $context->getResult($nodeId);

        return null !== $step && null !== $result && $result->isSuccessful() && [] !== $result->files
            && in_array($step->capability, self::FILE_MAKERS, true);
    }

    /**
     * The reply text, with the sentence of every dependency that failed and
     * says so itself ({@see NodeResult::explainedFailure()}). That sentence
     * is written for the person, so it joins the reply as a paragraph of
     * its own, without a step label around it.
     *
     * A text the planner wrote before any step ran ("Here is the document")
     * announces a result that did not come. It is dropped, and the sentence
     * is the reply. A text that comes from another step is kept.
     */
    public static function withExplainedFailures(TaskNode $node, NodeContext $context, string $text): string
    {
        $sentences = [];
        foreach ($node->dependsOn as $dep) {
            $result = $context->getResult($dep);
            $sentence = null !== $result && $result->isExplainedFailure() ? trim((string) $result->error) : '';
            if ('' !== $sentence && !str_contains($text, $sentence) && !in_array($sentence, $sentences, true)) {
                $sentences[] = $sentence;
            }
        }
        if ([] === $sentences) {
            return $text;
        }

        $fromAStep = self::rawReferencesANode($node->inputs['text'] ?? null) ? rtrim($text) : '';

        return implode("\n\n", '' === trim($fromAStep) ? $sentences : [$fromAStep, ...$sentences]);
    }

    /**
     * @param array<string, string> $missing
     */
    public static function render(array $missing, ?TaskNode $node = null, ?NodeContext $context = null, string $resolvedText = ''): string
    {
        $rendered = self::renderData($missing);
        $note = self::recoveryNote($node, $context, $resolvedText.$rendered);
        if ('' === $note) {
            return $rendered;
        }
        if ('' === $rendered) {
            return "\n\n---\n".$note;
        }

        return $rendered."\n".$note;
    }

    /**
     * @param array<string, string> $missing
     */
    private static function renderData(array $missing): string
    {
        $blocks = self::renderBlocks($missing);
        if ('' === $blocks) {
            return '';
        }

        $mentionsFailure = false;
        foreach ($missing as $label => $text) {
            if (str_ends_with((string) $label, ' · FAILED')) {
                $mentionsFailure = true;
                break;
            }
        }

        // Prompt-only. A failed step may be a tool answer (NotFound) or a
        // request that never completed. Do not tell the model the step "did
        // run", and do not forbid "does not exist" — that is often the answer.
        $failureLine = $mentionsFailure
            ? "\nA step marked FAILED was attempted. Describe that block in the user's language. Do not claim that no connection is configured."
            : '';

        return "\n\n---\nData returned by the previous steps of this request."
            ."\nUse it as the source of truth for your answer and never claim it was not provided."
            .$failureLine
            .$blocks;
    }

    /**
     * What a widened read actually matched, even when `$nX.text` is already
     * in the prompt. Empty stays empty: one sentence, one next step.
     */
    private static function recoveryNote(?TaskNode $node, ?NodeContext $context, string $already): string
    {
        if (null === $node || null === $context) {
            return '';
        }

        $notes = [];
        foreach ($node->dependsOn as $dep) {
            $result = $context->getResult($dep);
            if (null === $result) {
                continue;
            }
            $note = self::noteFor($result);
            if ('' === $note || str_contains($already, $note)) {
                continue;
            }
            $notes[] = $note;
        }

        return implode("\n", $notes);
    }

    private static function noteFor(NodeResult $result): string
    {
        $recovery = $result->metadata['recovery'] ?? null;
        if (!is_array($recovery) || !is_array($recovery['attempts'] ?? null)) {
            return '';
        }

        $queries = [];
        foreach ($recovery['attempts'] as $attempt) {
            if (!is_array($attempt)) {
                continue;
            }
            $query = $attempt['query'] ?? null;
            if (is_string($query) && '' !== trim($query)) {
                $queries[] = trim($query);
            }
        }
        $matched = $recovery['matched_query'] ?? null;
        $first = $queries[0] ?? '';
        if (is_string($matched) && '' !== trim($matched) && trim($matched) !== $first) {
            return sprintf(
                "Search for '%s' found nothing; results below are for '%s'. Tell the user which title you matched.",
                $first,
                trim($matched),
            );
        }
        if (true === ($recovery['empty'] ?? false)) {
            $list = [] === $queries ? 'the requested item' : implode(', ', $queries);

            return sprintf(
                'Searches for %s found nothing. Say that in one sentence and offer one concrete next step, such as checking the spelling or whether this connection can see that page. Do not guess other causes.',
                $list,
            );
        }

        return '';
    }

    /**
     * The labelled blocks only, for a reply that is shown as-is.
     * {@see render()} adds instructions for a model; those must not reach the user.
     *
     * @param array<string, string> $missing
     */
    public static function renderBlocks(array $missing): string
    {
        if ([] === $missing) {
            return '';
        }

        $blocks = [];
        foreach ($missing as $label => $text) {
            $blocks[] = '['.$label."]\n".TaskFileText::shorten($text, self::MAX_CHARS_PER_STEP);
        }

        return "\n\n".implode("\n\n", $blocks);
    }

    /**
     * Node ids whose output had to be appended (for the runner's log line).
     *
     * @param array<string, string> $missing
     *
     * @return list<string>
     */
    public static function labels(array $missing): array
    {
        return array_map('strval', array_keys($missing));
    }

    private static function label(string $nodeId, NodeResult $result): string
    {
        $query = $result->metadata['query'] ?? null;
        if (is_string($query) && '' !== trim($query)) {
            return $nodeId.' · '.trim($query);
        }

        return $nodeId;
    }

    private static function rawReferencesANode(mixed $raw): bool
    {
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (self::rawReferencesANode($item)) {
                    return true;
                }
            }

            return false;
        }

        return is_string($raw) && 1 === preg_match('/\$\{?(?!message\.)[A-Za-z0-9_]+\.[A-Za-z]+\}?/', $raw);
    }

    private static function flatten(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $part = self::flatten($item);
                if ('' !== $part) {
                    $parts[] = $part;
                }
            }

            return implode("\n\n", $parts);
        }

        return '';
    }
}
