<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution;

use App\Service\Multitask\Plan\TaskPlan;

/**
 * What a finished step of a paused run hands to the steps after the pause.
 * The step card holds what a person sees: no text of a search or a tool, one
 * file, no fields. This holds the rest, so the step has the same output after
 * the pause as before it.
 */
final readonly class StepOutput
{
    private const FLAGS = [NodeResult::META_REPORTABLE, NodeResult::META_EXPLAINED];

    /** Outputs {@see NodeResult} holds itself; every other field a step refers to is in the metadata. */
    private const OWN_FIELDS = ['', 'text', 'summary', 'error', 'files'];

    /**
     * A plan that waits for the person goes on later from its step rows, so
     * they also keep what the finished steps hand on.
     *
     * @param array<string, array<string, mixed>> $rows the card of each step, keyed by step
     *
     * @return array<string, array<string, mixed>>
     */
    public static function addTo(array $rows, TaskPlan $plan, NodeContext $context): array
    {
        $results = $context->allResults();
        $waits = array_filter($results, static fn (NodeResult $result): bool => NodeStatus::WaitingApproval === $result->status);
        if ([] === $waits) {
            return $rows;
        }
        foreach ($results as $nodeId => $result) {
            $rows[$nodeId]['output'] = self::of($plan, (string) $nodeId, $result);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed> empty when the card says it all
     */
    public static function of(TaskPlan $plan, string $nodeId, NodeResult $result): array
    {
        if (!$result->isSuccessful() && NodeStatus::Failed !== $result->status) {
            return [];
        }
        $fields = [];
        foreach (self::fieldsTakenFrom($plan, $nodeId) as $path) {
            $value = self::read($result->metadata, explode('.', $path));
            if (null !== $value) {
                $fields[$path] = $value;
            }
        }

        return array_filter([
            'text' => $result->text,
            'files' => $result->files,
            'fields' => $fields,
            'flags' => array_values(array_filter(self::FLAGS, static fn (string $flag): bool => true === ($result->metadata[$flag] ?? false))),
        ], static fn (mixed $part): bool => null !== $part && '' !== $part && [] !== $part);
    }

    /**
     * Puts a stored output back on the result the step's card gives.
     *
     * @param array<array-key, mixed> $stored
     */
    public static function restore(NodeResult $result, array $stored): NodeResult
    {
        $metadata = $result->metadata;
        foreach (is_array($stored['fields'] ?? null) ? $stored['fields'] : [] as $path => $value) {
            $metadata = array_replace_recursive($metadata, self::nest(explode('.', (string) $path), $value));
        }
        foreach (is_array($stored['flags'] ?? null) ? $stored['flags'] : [] as $flag) {
            if (in_array($flag, self::FLAGS, true)) {
                $metadata[$flag] = true;
            }
        }
        $files = [];
        foreach (is_array($stored['files'] ?? null) ? $stored['files'] : [] as $file) {
            if (is_array($file)) {
                $files[] = $file;
            }
        }

        return new NodeResult(
            $result->status,
            is_string($stored['text'] ?? null) ? $stored['text'] : $result->text,
            [] !== $files ? $files : $result->files,
            $metadata,
            $result->error,
        );
    }

    /**
     * The fields later steps take from this one, as `{"from": "step_1", "field": "fields.id"}`.
     *
     * @return list<string>
     */
    private static function fieldsTakenFrom(TaskPlan $plan, string $nodeId): array
    {
        $fields = [];
        $collect = static function (mixed $value) use (&$collect, &$fields, $nodeId): void {
            if (!is_array($value)) {
                return;
            }
            $field = is_string($value['field'] ?? null) ? trim($value['field']) : '';
            if (($value['from'] ?? null) === $nodeId && !in_array($field, self::OWN_FIELDS, true)) {
                $fields[$field] = true;
            }
            foreach ($value as $inner) {
                $collect($inner);
            }
        };
        foreach ($plan->nodes as $node) {
            $collect($node->inputs);
            $collect($node->params);
        }

        return array_map(strval(...), array_keys($fields));
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $path
     */
    private static function read(array $data, array $path): mixed
    {
        $value = $data;
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param list<string> $path
     *
     * @return array<array-key, mixed>
     */
    private static function nest(array $path, mixed $value): array
    {
        foreach (array_reverse($path) as $key) {
            $value = [$key => $value];
        }

        return is_array($value) ? $value : [];
    }
}
