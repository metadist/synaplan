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
                $delivery,
                $sentence,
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
     * works on every mail is not what was asked for. An address the person did
     * not write is made up, however likely it looks.
     *
     * @param list<string> $senders
     * @param list<string> $words
     */
    private static function byMail(array $senders, array $words, string $task, string $delivery, string $sentence): self
    {
        $addresses = [];
        $names = [];
        foreach ($senders as $sender) {
            // "Ada <ada@example.org>" and "*@example.org" say an address too.
            $address = 1 === preg_match('/<([^<>\s]+@[^<>\s]+)>/', $sender, $inside) ? $inside[1] : $sender;
            $address = str_starts_with($address, '*@') ? substr($address, 1) : $address;
            if (1 === preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/i', $address)) {
                $address = '@'.$address;
            }
            if (1 !== preg_match('/^[^\s@]*@[^\s@]+\.[^\s@]+$/', $address)) {
                $names[] = $sender;
            } elseif (null !== self::written(ltrim($address, '@'), $sentence)) {
                $addresses[] = $address;
            } else {
                $names[] = self::nameIn($sender, $sentence);
            }
        }
        $known = [] === $names;
        $names = array_values(array_unique(array_filter($names, static fn (string $name): bool => '' !== $name)));

        return new self(
            self::MAIL,
            task: $task,
            delivery: $delivery,
            mailFrom: $addresses,
            mailContains: [] === $words && [] === $addresses ? $names : $words,
            senderKnown: $known,
        );
    }

    /** The name an address was made up from, empty when the person wrote none of its parts. */
    private static function nameIn(string $sender, string $sentence): string
    {
        [$person, $domain] = explode('@', preg_replace('/^[^<]*<|>.*$/', '', $sender) ?? '') + ['', ''];
        // "telekom" of "mail.telekom.de": what a company is called is the longest part.
        $labels = array_slice(explode('.', '' !== $domain ? $domain : $person), 0, -1);
        usort($labels, static fn (string $one, string $other): int => strlen($other) <=> strlen($one));
        foreach ([trim(explode('<', $sender)[0]), ...$labels, $person] as $part) {
            $written = '' !== $part ? self::written($part, $sentence) : null;
            if (null !== $written) {
                return $written;
            }
        }

        return '';
    }

    /** These words as they stand in the sentence, null when they are only a part of a word there or not at all. */
    private static function written(string $words, string $sentence): ?string
    {
        return 1 === preg_match('/(?<![\p{L}\p{N}])'.preg_quote($words, '/').'(?![\p{L}\p{N}])/iu', $sentence, $found) ? $found[0] : null;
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
