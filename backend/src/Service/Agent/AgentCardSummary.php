<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Service\SavedTask\SavedTaskDelivery;

/**
 * Language-neutral sentence for an agent gallery card.
 *
 * Same contract as SavedTaskSummary: codes, never English prose. The
 * frontend translates every fragment. A draft, a paused and an archived
 * agent run nothing, so they say that instead of a schedule. A published
 * agent names a schedule or mail rule only while its saved task is on, for
 * the task does the work; when none is, `task` says how it was stopped.
 */
final readonly class AgentCardSummary
{
    public const KEY_DRAFT = 'assistants.cardSummary.draft';
    public const KEY_PAUSED = 'assistants.cardSummary.paused';
    public const KEY_ARCHIVED = 'assistants.cardSummary.archived';
    public const KEY_SENTENCE = 'assistants.cardSummary.sentence';

    /**
     * @param array<string, mixed>  $definition
     * @param array<string, string> $taskStatus the saved tasks behind the triggers ({@see AgentTriggerTasks::statuses()})
     *
     * @return array{key: string, params: array<string, string>}
     */
    public function describe(string $status, array $definition, array $taskStatus): array
    {
        $notLive = match ($status) {
            Agent::STATUS_DRAFT => self::KEY_DRAFT,
            Agent::STATUS_PAUSED => self::KEY_PAUSED,
            Agent::STATUS_ARCHIVED => self::KEY_ARCHIVED,
            default => null,
        };
        if (null !== $notLive) {
            return ['key' => $notLive, 'params' => []];
        }

        $triggers = is_array($definition['triggers'] ?? null) ? $definition['triggers'] : [];
        $events = is_array($triggers['events'] ?? null) ? $triggers['events'] : [];
        $schedules = is_array($triggers['schedules'] ?? null) ? $triggers['schedules'] : [];

        $mailRules = $this->mailRules($events);
        $schedules = array_values(array_filter($schedules, is_array(...)));
        $mail = $this->running($mailRules, $taskStatus);
        $liveSchedules = $this->running($schedules, $taskStatus);
        $channels = $this->enabledChannels($events);

        $params = $this->whenParams($mail, $liveSchedules, $channels);
        $params['reads'] = $this->reads($definition, $mail, $liveSchedules);
        $params['saves'] = $this->saves($liveSchedules);
        $stopped = [] === $mail && [] === $liveSchedules ? $this->stopped([...$mailRules, ...$schedules], $taskStatus) : null;
        if (null !== $stopped) {
            $params['task'] = $stopped;
        }

        return ['key' => self::KEY_SENTENCE, 'params' => $params];
    }

    /**
     * @param list<array<string, mixed>> $mail
     * @param list<array<string, mixed>> $schedules
     * @param list<array<string, mixed>> $channels
     *
     * @return array<string, string>
     */
    private function whenParams(array $mail, array $schedules, array $channels): array
    {
        $automated = count($mail) + count($schedules);
        if ($automated > 1) {
            return ['when' => 'several'];
        }
        if (1 === count($mail)) {
            return ['when' => 'inboundEmail'];
        }
        if (1 === count($schedules)) {
            return $this->scheduleWhen($schedules[0]);
        }
        if ([] !== $channels) {
            return ['when' => 'channel'];
        }

        return ['when' => 'chat'];
    }

    /**
     * @param array<string, mixed> $schedule
     *
     * @return array<string, string>
     */
    private function scheduleWhen(array $schedule): array
    {
        $tz = is_string($schedule['tz'] ?? null) && '' !== $schedule['tz'] ? $schedule['tz'] : 'UTC';
        $every = is_array($schedule['every'] ?? null) ? $schedule['every'] : null;
        if (null === $every) {
            return ['when' => 'schedule'];
        }

        $unit = is_string($every['unit'] ?? null) ? $every['unit'] : '';
        $at = is_string($every['at'] ?? null) ? $every['at'] : '';

        return match ($unit) {
            'hour' => ['when' => 'interval', 'minutes' => '60'],
            'day' => ['when' => 'daily', 'at' => $at, 'tz' => $tz],
            'weekday' => ['when' => 'weekly', 'at' => $at, 'tz' => $tz],
            default => ['when' => 'schedule'],
        };
    }

    /**
     * @param array<string, mixed>       $definition
     * @param list<array<string, mixed>> $mail
     * @param list<array<string, mixed>> $schedules
     */
    private function reads(array $definition, array $mail, array $schedules): string
    {
        if ([] !== $mail) {
            return 'mailbox';
        }
        foreach ($schedules as $schedule) {
            $text = strtolower((string) ($schedule['instruction'] ?? ''));
            if (str_contains($text, 'mailbox')) {
                return 'mailbox';
            }
        }

        $knowledge = is_array($definition['knowledge'] ?? null) ? $definition['knowledge'] : [];
        $folders = is_array($knowledge['folders'] ?? null) ? $knowledge['folders'] : [];
        $fileIds = is_array($knowledge['fileIds'] ?? null) ? $knowledge['fileIds'] : [];
        $ownFolder = !array_key_exists('ownFolder', $knowledge) || true === $knowledge['ownFolder'];
        if ($ownFolder || [] !== $folders || [] !== $fileIds || true === ($knowledge['includeUserFiles'] ?? false)) {
            return 'knowledge';
        }

        return 'instruction';
    }

    /**
     * @param list<array<string, mixed>> $schedules
     */
    private function saves(array $schedules): string
    {
        foreach ($schedules as $schedule) {
            if (SavedTaskDelivery::EMAIL === ($schedule['delivery'] ?? null)) {
                return 'email';
            }
        }

        return 'reply';
    }

    /**
     * @param array<array-key, mixed> $events
     *
     * @return list<array<string, mixed>>
     */
    private function mailRules(array $events): array
    {
        $out = [];
        foreach ($events as $event) {
            if (is_array($event) && 'mail' === ($event['kind'] ?? '') && isset($event['rule'])) {
                $out[] = $event;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $triggers
     * @param array<string, string>      $taskStatus
     *
     * @return list<array<string, mixed>>
     */
    private function running(array $triggers, array $taskStatus): array
    {
        return array_values(array_filter(
            $triggers,
            static fn (array $trigger): bool => AgentTriggerTasks::ON === self::taskOf($trigger, $taskStatus),
        ));
    }

    /**
     * How the saved task of a trigger that should run is stopped, or null
     * when none is. An automatic pause comes first: nobody chose it.
     *
     * @param list<array<string, mixed>> $triggers
     * @param array<string, string>      $taskStatus
     */
    private function stopped(array $triggers, array $taskStatus): ?string
    {
        $found = null;
        foreach ($triggers as $trigger) {
            $task = $this->isEnabled($trigger) ? self::taskOf($trigger, $taskStatus) : null;
            if (AgentTriggerTasks::PAUSED_AUTO === $task) {
                return $task;
            }
            $found = $task ?? $found;
        }

        return $found;
    }

    /**
     * @param array<string, mixed>  $trigger
     * @param array<string, string> $taskStatus
     */
    private static function taskOf(array $trigger, array $taskStatus): ?string
    {
        $id = $trigger['id'] ?? null;

        return is_string($id) ? $taskStatus[$id] ?? null : null;
    }

    /**
     * @param list<mixed> $events
     *
     * @return list<array<string, mixed>>
     */
    private function enabledChannels(array $events): array
    {
        $out = [];
        foreach ($events as $event) {
            if (!is_array($event) || !in_array($event['kind'] ?? '', ['widget', 'whatsapp'], true)) {
                continue;
            }
            if ($this->isEnabled($event)) {
                $out[] = $event;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function isEnabled(array $item): bool
    {
        return !array_key_exists('enabled', $item) || (bool) $item['enabled'];
    }
}
