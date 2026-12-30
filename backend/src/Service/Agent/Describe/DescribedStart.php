<?php

declare(strict_types=1);

namespace App\Service\Agent\Describe;

use App\Service\SavedTask\SavedTaskDelivery;

/**
 * What starts the agent a sentence asks for, what one run then does, and where
 * its result goes.
 */
final readonly class DescribedStart
{
    public const CHAT = 'chat';
    public const SCHEDULE = 'schedule';
    public const MAIL = 'mail';

    public const KINDS = [self::CHAT, self::SCHEDULE, self::MAIL];
    public const UNITS = ['hour', 'day', 'weekday', 'week', 'month'];

    private const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    /** The last day every month has. A schedule for the 31st skips the months without one. */
    private const LAST_COMMON_DAY = 28;
    private const NO_TIME_GIVEN = ['unit' => 'day', 'on' => '', 'at' => '08:00'];
    private const MOST_SCHEDULES = 7;
    private const MOST_WORDS = 10;
    private const WORD_LENGTH = 200;
    private const TASK_LENGTH = 4000;

    /**
     * @param list<array{unit: string, on: string, at: string}> $schedules
     * @param bool                                              $exact        false when a schedule cannot say the times asked for
     * @param string                                            $task         what one run has to do
     * @param list<string>                                      $mailFrom     addresses, or domains with an @ in front
     * @param list<string>                                      $mailContains
     * @param bool                                              $senderKnown  false when a sender was named without an address
     */
    private function __construct(
        public string $kind,
        public array $schedules = [],
        public bool $exact = true,
        public string $task = '',
        public string $delivery = SavedTaskDelivery::CHAT,
        public array $mailFrom = [],
        public array $mailContains = [],
        public bool $senderKnown = true,
    ) {
    }

    public static function byChat(): self
    {
        return new self(self::CHAT);
    }

    /**
     * @param array<array-key, mixed> $reply
     */
    public static function fromReply(array $reply, string $sentence): self
    {
        $task = ReplyText::block($reply['task'] ?? null, self::TASK_LENGTH);
        $task = '' !== $task ? $task : $sentence;
        $delivery = SavedTaskDelivery::EMAIL === ($reply['delivery'] ?? null) ? SavedTaskDelivery::EMAIL : SavedTaskDelivery::CHAT;

        return match ($reply['when'] ?? null) {
            self::SCHEDULE => self::bySchedule($reply['schedules'] ?? null, false !== ($reply['exact'] ?? true), $task, $delivery),
            self::MAIL => self::byMail(
                ReplyText::lines($reply['mail_from'] ?? null, self::MOST_WORDS, self::WORD_LENGTH),
                ReplyText::lines($reply['mail_contains'] ?? null, self::MOST_WORDS, self::WORD_LENGTH),
                $task,
            ),
            default => self::byChat(),
        };
    }

    /**
     * The times of the answer as a schedule can have them. Whatever has to be
     * replaced or left out makes them the closest ones, never silently.
     */
    private static function bySchedule(mixed $listed, bool $exact, string $task, string $delivery): self
    {
        $schedules = [];
        foreach (is_array($listed) ? $listed : [] as $item) {
            $unit = is_array($item) ? ($item['unit'] ?? null) : null;
            if (!is_string($unit) || !in_array($unit, self::UNITS, true)) {
                $exact = false;
                continue;
            }
            $on = self::said($item['on'] ?? null);
            $at = self::said($item['at'] ?? null);
            $time = self::time($at);
            $day = match ($unit) {
                'week' => in_array($on, self::WEEKDAYS, true) ? $on : null,
                'month' => self::monthDay($on),
                default => in_array($on, self::WEEKDAYS, true) ? null : '',
            };
            $exact = $exact && ('' === $on || null !== $day) && ('' === $at || 'hour' === $unit || null !== $time);
            $schedule = [
                'unit' => $unit,
                'on' => $day ?? self::closestDay($unit, $on),
                'at' => $time ?? ('hour' === $unit ? '00:00' : self::NO_TIME_GIVEN['at']),
            ];
            if (!in_array($schedule, $schedules, true)) {
                $schedules[] = $schedule;
            }
        }
        if ([] === $schedules) {
            return new self(self::SCHEDULE, [self::NO_TIME_GIVEN], false, $task, $delivery);
        }

        return new self(
            self::SCHEDULE,
            array_slice($schedules, 0, self::MOST_SCHEDULES),
            $exact && count($schedules) <= self::MOST_SCHEDULES,
            $task,
            $delivery,
        );
    }

    /**
     * A mail is recognized by an address or a domain, not by a name. A name is
     * looked for in the mail when nothing else narrows it down: an agent that
     * works on every mail is not what was asked for.
     *
     * @param list<string> $senders
     * @param list<string> $words
     */
    private static function byMail(array $senders, array $words, string $task): self
    {
        $addresses = [];
        $names = [];
        foreach ($senders as $sender) {
            // "Ada <ada@example.org>" and "*@example.org" say an address too.
            $sender = 1 === preg_match('/<([^<>\s]+@[^<>\s]+)>/', $sender, $inside) ? $inside[1] : $sender;
            $sender = str_starts_with($sender, '*@') ? substr($sender, 1) : $sender;
            if (1 === preg_match('/^[^\s@]*@[^\s@]+\.[^\s@]+$/', $sender)) {
                $addresses[] = $sender;
            } elseif (1 === preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/i', $sender)) {
                $addresses[] = '@'.$sender;
            } else {
                $names[] = $sender;
            }
        }

        return new self(
            self::MAIL,
            task: $task,
            mailFrom: $addresses,
            mailContains: [] === $words && [] === $addresses ? $names : $words,
            senderKnown: [] === $names,
        );
    }

    private static function said(mixed $value): string
    {
        return is_scalar($value) ? strtolower(trim((string) $value)) : '';
    }

    /** The day of the month, null when not every month has it or it is none. */
    private static function monthDay(string $on): ?string
    {
        $day = 1 === preg_match('/^(\d{1,2})(?:\.|st|nd|rd|th)?$/', $on, $match) ? (int) $match[1] : 0;

        return $day >= 1 && $day <= self::LAST_COMMON_DAY ? (string) $day : null;
    }

    private static function closestDay(string $unit, string $on): string
    {
        return match ($unit) {
            'week' => self::WEEKDAYS[0],
            'month' => 'last' === $on || (int) $on > self::LAST_COMMON_DAY ? (string) self::LAST_COMMON_DAY : '1',
            default => '',
        };
    }

    /** "7:00", "16.30", "16:30:00", "7 pm" and "7:30 PM" as HH:MM. */
    private static function time(string $at): ?string
    {
        if (1 !== preg_match('/^(\d{1,2})(?:[:.](\d{2})(?::\d{2})?)?\s*(am|pm)?$/', $at, $time)) {
            return null;
        }
        $hour = (int) $time[1];
        $minute = (int) ($time[2] ?? 0);
        $half = $time[3] ?? '';
        if ('' !== $half) {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = $hour % 12 + ('pm' === $half ? 12 : 0);
        }

        return $hour <= 23 && $minute <= 59 ? sprintf('%02d:%02d', $hour, $minute) : null;
    }
}
