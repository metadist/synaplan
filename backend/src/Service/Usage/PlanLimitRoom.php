<?php

declare(strict_types=1);

namespace App\Service\Usage;

/**
 * What a plan limit still has room for. The limit counts usage rows, and some
 * work writes its row only when it ends. Such work is held against the room
 * that is left, so that nobody can start more than the plan allows.
 */
final class PlanLimitRoom
{
    /**
     * The tighter of the hourly and the monthly limit; PHP_INT_MAX without one.
     *
     * @param array<string, mixed> $check what {@see \App\Service\RateLimitService::checkLimit()} said
     */
    public static function left(array $check): int
    {
        return min(self::remaining($check), self::remaining(self::hourly($check)));
    }

    /**
     * @param array<string, mixed> $check      what {@see \App\Service\RateLimitService::checkLimit()} said
     * @param \Closure(): int      $notCounted how much is under way and has no usage row yet; asked only where a limit applies
     *
     * @return array<string, mixed> the same answer, or the refusal when that fills the room
     */
    public static function hold(array $check, \Closure $notCounted): array
    {
        $left = self::left($check);
        if (!($check['allowed'] ?? false) || \PHP_INT_MAX === $left) {
            return $check;
        }

        $held = $notCounted();
        if ($held < $left) {
            return $check;
        }

        // The refusal names the limit that is used up: the hour's when it is the tighter one.
        $hourly = self::hourly($check);
        $reached = self::remaining($hourly) < self::remaining($check) ? $hourly + $check : $check;

        return ['allowed' => false, 'used' => (int) ($reached['used'] ?? 0) + $held, 'remaining' => 0] + $reached;
    }

    /**
     * @param array<string, mixed> $check
     */
    private static function remaining(array $check): int
    {
        return \is_int($check['remaining'] ?? null) ? $check['remaining'] : \PHP_INT_MAX;
    }

    /**
     * @param array<string, mixed> $check
     *
     * @return array<string, mixed>
     */
    private static function hourly(array $check): array
    {
        return \is_array($check['hourly'] ?? null) ? $check['hourly'] : [];
    }
}
