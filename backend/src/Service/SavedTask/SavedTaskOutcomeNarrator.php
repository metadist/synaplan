<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Service\Multitask\Execution\HostOnlyAddresses;

/**
 * Turns a failed Saved Task run into one honest sentence: what finished,
 * and what did not. Avoids "Nothing was sent or saved" after a later step fails.
 * The sentence is in the owner's account language; a step's own reason stays
 * as the tool or the provider wrote it.
 */
final readonly class SavedTaskOutcomeNarrator
{
    /** A step's own error can be a whole answer of the other system. */
    private const MAX_REASON_LENGTH = 500;

    /**
     * Our own refusals end with a link to the page that changes them
     * ("[Open Skills](/skills)"). A run's error is shown as plain text, where
     * the link would read as raw Markdown, so the sentence goes without it.
     */
    private const REFUSAL_LINK = '/\s\[[^\[\]\n]+\]\(\/[^)\s]*\)$/u';

    public function __construct(
        private SavedTaskWording $wording,
    ) {
    }

    /**
     * Why a run ended before its first step: `usage_limit`,
     * `instruction_missing` or `instruction_empty`.
     */
    public function notStarted(string $why, ?string $locale): string
    {
        return $this->wording->say('not_started.'.$why, $locale);
    }

    /**
     * Why a run in which no step succeeded ended: the step that failed, with
     * its own reason. Null for every other run. A run in which one step
     * finished and another failed stays completed, and its reply names the
     * failed step. The hidden reply step is no step here: a reply that
     * explains the failure does not make the run a success.
     *
     * @param array<string, mixed>    $result
     * @param array<array-key, mixed> $cards
     * @param string|null             $locale the owner's account language
     */
    public function nothingSucceeded(array $result, array $cards, ?string $locale = null): ?string
    {
        $multitask = $result['response']['metadata']['multitask'] ?? null;
        if (!is_array($multitask) || true !== ($multitask['no_step_succeeded'] ?? false)) {
            return null;
        }

        $byNode = is_array($multitask['node_statuses'] ?? null) ? $multitask['node_statuses'] : [];
        $named = null;
        foreach ($cards as $card) {
            if (!is_array($card)) {
                continue;
            }
            $nodeId = is_string($card['nodeId'] ?? $card['node_id'] ?? null) ? (string) ($card['nodeId'] ?? $card['node_id']) : '';
            $status = is_string($byNode[$nodeId] ?? null) ? $byNode[$nodeId] : ($card['state'] ?? $card['status'] ?? '');
            $reason = is_string($card['error'] ?? null) ? $this->plainReason($card['error']) : '';
            // The step that failed explains the run. A skipped step names the
            // step it waited for, so it speaks only when no step failed.
            $rank = ('failed' === $status ? 2 : 0) + ('' !== $reason ? 1 : 0);
            if (null === $named || $rank > $named['rank']) {
                $named = ['rank' => $rank, 'label' => $this->label(is_string($card['capability'] ?? null) ? $card['capability'] : 'step', $locale), 'reason' => $reason];
            }
        }
        if (null === $named) {
            return $this->wording->say('stopped_before', $locale);
        }
        if ('' === $named['reason']) {
            return $this->wording->say('step_failed', $locale, ['step' => $named['label']]);
        }
        $reason = mb_strimwidth($named['reason'], 0, self::MAX_REASON_LENGTH, '…');

        return $this->wording->say('step_failed_because', $locale, [
            'step' => $named['label'],
            'reason' => 1 === preg_match('/[.!?…)]$/u', $reason) ? $reason : $reason.'.',
        ]);
    }

    private function plainReason(string $error): string
    {
        $text = trim($error);

        return HostOnlyAddresses::in(trim(preg_replace(self::REFUSAL_LINK, '', $text) ?? $text));
    }

    /**
     * @param array<string, mixed>       $result
     * @param list<array<string, mixed>> $cards
     * @param string|null                $locale the owner's account language
     */
    public function failureMessage(array $result, array $cards, ?string $processorError = null, ?string $locale = null): string
    {
        $done = [];
        $failed = [];
        foreach ($this->statuses($result, $cards) as [$capability, $status]) {
            $label = $this->label($capability, $locale);
            if ('done' === $status || 'stopped' === $status) {
                $done[$label] = true;
            } elseif ('failed' === $status) {
                $failed[$label] = true;
            }
        }
        // Two steps of one kind, one of them failed: that kind did not complete.
        $doneLabels = array_values(array_diff(array_keys($done), array_keys($failed)));
        $failedLabels = array_keys($failed);
        if ([] !== $doneLabels && [] !== $failedLabels) {
            return $this->wording->say('finished_and_failed', $locale, [
                'done' => $this->join($doneLabels, $locale),
                'failed' => $this->join($failedLabels, $locale),
            ]);
        }
        if ([] !== $doneLabels) {
            return $this->wording->say('finished_unconfirmed', $locale, ['done' => $this->join($doneLabels, $locale)]);
        }
        if (is_string($processorError) && '' !== trim($processorError)
            && !str_contains($processorError, 'Nothing was sent or saved')) {
            return $processorError;
        }

        return $this->wording->say('stopped_before', $locale);
    }

    /**
     * @param array<string, mixed>       $result
     * @param list<array<string, mixed>> $cards
     *
     * @return list<array{0: string, 1: string}> one [capability, status] pair per step
     */
    private function statuses(array $result, array $cards): array
    {
        $out = [];
        $response = is_array($result['response'] ?? null) ? $result['response'] : [];
        $metadata = is_array($response['metadata'] ?? null) ? $response['metadata'] : [];
        $multitask = is_array($metadata['multitask'] ?? null) ? $metadata['multitask'] : [];
        $byNode = is_array($multitask['node_statuses'] ?? null) ? $multitask['node_statuses'] : [];
        foreach ($cards as $card) {
            $capability = is_string($card['capability'] ?? null) ? $card['capability'] : 'step';
            $nodeId = is_string($card['nodeId'] ?? $card['node_id'] ?? null) ? (string) ($card['nodeId'] ?? $card['node_id']) : '';
            $status = is_string($card['state'] ?? $card['status'] ?? null) ? (string) ($card['state'] ?? $card['status']) : '';
            if ('' !== $nodeId && is_string($byNode[$nodeId] ?? null)) {
                $status = $byNode[$nodeId];
            }
            if ('' !== $status) {
                $out[] = [$capability, $status];
            }
        }
        if ([] === $out && [] !== $byNode) {
            foreach ($byNode as $status) {
                if (is_string($status)) {
                    $out[] = ['step', $status];
                }
            }
        }

        return $out;
    }

    private function label(string $capability, ?string $locale): string
    {
        return $this->wording->say('step.'.match ($capability) {
            'email_me', 'save_to_folder', 'save_to_notion', 'outbound_webhook', 'email_search', 'calendar_event', 'folder_fetch' => $capability,
            'tool_call', 'mcp_action' => 'connected_action',
            'chat', 'summarize' => 'answer',
            default => 'other',
        }, $locale);
    }

    /**
     * @param list<string> $parts
     */
    private function join(array $parts, ?string $locale): string
    {
        if (1 === count($parts)) {
            return $parts[0];
        }
        $last = array_pop($parts);

        return $this->wording->say('list', $locale, ['first' => implode(', ', $parts), 'last' => $last]);
    }
}
