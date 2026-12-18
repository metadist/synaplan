<?php

declare(strict_types=1);

namespace App\Service\Email;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Prompt\TimeContextBuilder;
use Psr\Log\LoggerInterface;

/**
 * The first day a mail search reads, worked out when the search runs.
 *
 * The planner writes `since` either as a fixed day (`2026-12-01`, a date the
 * user named) or as a period relative to now (`last_week`, `yesterday`). A
 * saved task replays the stored step on every scheduled run, so a period
 * must stay a period in the plan and become a day only here: a weekly
 * "what did X write me last week?" then reads the week before each run,
 * not the week before the first one.
 *
 * Periods are resolved on the user's wall clock (profile timezone, then
 * country, then server; {@see TimeContextBuilder::localNow()}). Weeks start
 * on Monday. The result is a lower bound only, like a fixed day.
 */
final readonly class MailSearchSince
{
    /** Every period word the planner may write, for its skill description. */
    public const PERIODS = 'today, yesterday, this_week, last_week, this_month, last_month, this_year, last_year, last_N_days, last_N_weeks, last_N_months';

    public function __construct(
        private UserRepository $users,
        private TimeContextBuilder $time,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The day to search from for this run, or null for no lower bound.
     */
    public function resolve(?string $since, int $userId, ?string $countryCode = null): ?string
    {
        if (null === $since || '' === trim($since)) {
            return null;
        }

        $day = self::at($since, $this->time->localNow($this->profileTimezone($userId), $countryCode));
        if (null === $day) {
            $this->logger->info('Mail search start day not understood, searching without a date filter', [
                'since' => mb_substr(trim($since), 0, 40),
            ]);
        }

        return $day;
    }

    /**
     * `$since` as a day relative to `$localNow`: a fixed day stays as it
     * is, a period word becomes its first day, anything else is dropped
     * so the search runs without a date filter rather than with a broken one.
     */
    public static function at(string $since, \DateTimeImmutable $localNow): ?string
    {
        $value = trim($since);
        // A day, also with the time a planner sometimes adds: the day counts.
        if (1 === preg_match('/^(\d{4}-\d{2}-\d{2})(?:[T ][0-9:.]+(?:Z|[+-]\d{2}:?\d{2})?)?$/i', $value, $match)) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $match[1]);

            return false !== $day && $day->format('Y-m-d') === $match[1] ? $match[1] : null;
        }

        $period = (string) preg_replace('/[\s-]+/', '_', strtolower($value));
        $today = $localNow->setTime(0, 0);
        $year = (int) $today->format('Y');

        $day = match ($period) {
            'today' => $today,
            'yesterday' => $today->modify('-1 day'),
            'this_week' => $today->modify('monday this week'),
            'last_week' => $today->modify('monday this week')->modify('-7 days'),
            'this_month' => $today->modify('first day of this month'),
            'last_month' => $today->modify('first day of last month'),
            'this_year' => $today->setDate($year, 1, 1),
            'last_year' => $today->setDate($year - 1, 1, 1),
            default => self::lastSpan($period, $today),
        };

        return $day?->format('Y-m-d');
    }

    /** `last_3_days`, `last_2_weeks`, `last_6_months`: that span back from today. */
    private static function lastSpan(string $period, \DateTimeImmutable $today): ?\DateTimeImmutable
    {
        if (1 !== preg_match('/^last_(\d{1,3})_(day|week|month)s?$/', $period, $match)) {
            return null;
        }
        $count = (int) $match[1];
        if ($count < 1) {
            return null;
        }
        if ('month' !== $match[2]) {
            return $today->modify(sprintf('-%d %ss', $count, $match[2]));
        }

        // Months differ in length: 31 March minus one month is 28 February, not 3 March.
        $month = $today->modify('first day of this month')->modify(sprintf('-%d months', $count));

        return $month->setDate(
            (int) $month->format('Y'),
            (int) $month->format('n'),
            min((int) $today->format('j'), (int) $month->format('t')),
        );
    }

    private function profileTimezone(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        $user = $this->users->find($userId);
        $zone = $user instanceof User ? ($user->getUserDetails()['timezone'] ?? null) : null;

        return is_string($zone) && '' !== trim($zone) ? trim($zone) : null;
    }
}
