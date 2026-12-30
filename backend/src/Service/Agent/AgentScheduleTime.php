<?php

declare(strict_types=1);

namespace App\Service\Agent;

/**
 * When a schedule of an agent runs, in the terms a person picks it in. The
 * form stores `every`; a template stores the cron line it becomes. Both read
 * the same here, so a card says "every day at 07:00" for either.
 */
final readonly class AgentScheduleTime
{
    private const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /**
     * @param 'hour'|'day'|'weekday'|'week'|'month' $unit
     * @param string                                $on   the weekday in English, the day of the month, or ''
     * @param string                                $at   HH:MM
     */
    private function __construct(public string $unit, public string $on, public string $at)
    {
    }

    /**
     * Null for a cron line none of the choices of the form becomes.
     *
     * @param array<string, mixed> $schedule a schedule of an agent definition
     */
    public static function of(array $schedule): ?self
    {
        $cron = is_string($schedule['cron'] ?? null) ? trim($schedule['cron']) : '';
        if ('' === $cron) {
            return is_array($schedule['every'] ?? null) ? self::ofChoice($schedule['every']) : null;
        }
        if (1 !== preg_match('/^(\d{1,2}) (\*|\d{1,2}) (\*|\d{1,2}) \* (\*|1-5|[0-7])$/', $cron, $match)) {
            return null;
        }
        [, $minute, $hour, $monthDay, $weekday] = $match;
        if ('*' === $hour) {
            return '*' === $monthDay && '*' === $weekday ? new self('hour', '', '') : null;
        }
        $at = sprintf('%02d:%02d', (int) $hour, (int) $minute);
        if ('*' !== $monthDay) {
            return '*' === $weekday ? new self('month', $monthDay, $at) : null;
        }

        return match ($weekday) {
            '*' => new self('day', '', $at),
            '1-5' => new self('weekday', '', $at),
            default => new self('week', self::WEEKDAYS[(int) $weekday % 7], $at),
        };
    }

    /**
     * What the form stores, for a definition the validator has not completed.
     *
     * @param array<array-key, mixed> $every
     */
    private static function ofChoice(array $every): ?self
    {
        $at = is_string($every['at'] ?? null) ? $every['at'] : '08:00';
        $on = is_scalar($every['on'] ?? null) ? strtolower((string) $every['on']) : '';

        return match ($every['unit'] ?? null) {
            'hour' => new self('hour', '', ''),
            'day' => new self('day', '', $at),
            'weekday' => new self('weekday', '', $at),
            'week' => new self('week', in_array($on, self::WEEKDAYS, true) ? $on : 'monday', $at),
            'month' => new self('month', '' !== $on ? $on : '1', $at),
            default => null,
        };
    }
}
