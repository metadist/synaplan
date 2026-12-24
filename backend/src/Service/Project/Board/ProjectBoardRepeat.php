<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

/**
 * Puts right how a model writes a date that repeats. "Every Tuesday at
 * seven until the end of March" comes back in several forms: with the last
 * day as the end of the first evening, with a last day the rule does not
 * take, or with a first day that is no Tuesday. What was meant is plain in
 * each of them. Anything else stays as it is and is judged where every
 * item is ({@see \App\Service\Project\Item\ProjectItemInput}).
 */
final class ProjectBoardRepeat
{
    private const MOMENT = '/^(\d{4}-\d{2}-\d{2})(?:T(\d{2}:\d{2})(?::\d{2})?)?$/';
    private const UNTIL = '/^(\d{4})-?(\d{2})-?(\d{2})(?:T[\d:]+Z?)?$/';
    private const PERIODS = ['DAILY' => 'day', 'WEEKLY' => 'week', 'MONTHLY' => 'month', 'YEARLY' => 'year'];
    private const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $fields the item fields of one date
     *
     * @return array<string, mixed>
     */
    public static function settle(array $fields): array
    {
        $rule = \is_string($fields['rrule'] ?? null) ? self::parts($fields['rrule']) : [];
        $period = self::PERIODS[$rule['FREQ'] ?? ''] ?? null;
        if (null === $period) {
            return $fields;
        }
        if (1 === preg_match(self::UNTIL, $rule['UNTIL'] ?? '', $day)) {
            $rule['UNTIL'] = $day[1].$day[2].$day[3];
        }

        $start = self::moment($fields['startAt'] ?? null);
        if (null !== $start) {
            $end = self::moment($fields['endAt'] ?? null, $start);
            $every = max(1, (int) ($rule['INTERVAL'] ?? 1));
            // An end after the next one has begun is the last day of the row, not the end of the first.
            if (null !== $end && $end >= $start->modify("+{$every} {$period}")) {
                unset($fields['endAt']);
                if (!isset($rule['COUNT']) && !isset($rule['UNTIL'])) {
                    $rule['UNTIL'] = $end->format('Ymd');
                }
            }
            $ahead = 'WEEKLY' === $rule['FREQ'] ? self::daysToFirst($start, $rule['BYDAY'] ?? '') : 0;
            if ($ahead > 0) {
                foreach (['startAt', 'endAt'] as $field) {
                    $fields[$field] = self::later($fields[$field] ?? null, $ahead);
                }
                $fields = array_filter($fields, static fn (mixed $value): bool => null !== $value);
            }
        }
        $fields['rrule'] = implode(';', array_map(static fn (string $key, string $value): string => $key.'='.$value, array_keys($rule), $rule));

        return $fields;
    }

    /**
     * @return array<string, string> empty when the text is no rule
     */
    private static function parts(string $rule): array
    {
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^RRULE:/', '', strtoupper(trim($rule)))) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ('' === $key || '' === $value || isset($parts[$key])) {
                return [];
            }
            $parts[$key] = $value;
        }

        return $parts;
    }

    /** A day alone is taken at the time of day of $like, so the two compare. */
    private static function moment(mixed $value, ?\DateTimeImmutable $like = null): ?\DateTimeImmutable
    {
        if (!\is_string($value) || 1 !== preg_match(self::MOMENT, $value, $match)) {
            return null;
        }
        $text = $match[1].' '.($match[2] ?? $like?->format('H:i') ?? '00:00');
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $text, new \DateTimeZone('UTC'));

        return false !== $at && $at->format('Y-m-d H:i') === $text ? $at : null;
    }

    /** How many days after the start the first of the rule's week days is; 0 when the rule names none. */
    private static function daysToFirst(\DateTimeImmutable $start, string $days): int
    {
        $ahead = [];
        foreach (array_filter(explode(',', $days)) as $day) {
            if (!isset(self::WEEKDAYS[$day])) {
                return 0;
            }
            $ahead[] = (self::WEEKDAYS[$day] - (int) $start->format('N') + 7) % 7;
        }

        return [] === $ahead ? 0 : min($ahead);
    }

    private static function later(mixed $value, int $days): mixed
    {
        $at = self::moment($value);

        return null === $at || !\is_string($value) ? $value : $at->modify("+{$days} days")->format('Y-m-d').substr($value, 10);
    }
}
