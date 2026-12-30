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
    private const NO_TIME_GIVEN = ['unit' => 'day', 'on' => '', 'at' => '08:00'];
    private const MOST_SCHEDULES = 4;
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
            self::SCHEDULE => self::bySchedule(self::schedules($reply['schedules'] ?? null), false !== ($reply['exact'] ?? true), $task, $delivery),
            self::MAIL => self::byMail(
                ReplyText::lines($reply['mail_from'] ?? null, self::MOST_WORDS, self::WORD_LENGTH),
                ReplyText::lines($reply['mail_contains'] ?? null, self::MOST_WORDS, self::WORD_LENGTH),
                $task,
            ),
            default => self::byChat(),
        };
    }

    /**
     * @param list<array{unit: string, on: string, at: string}> $schedules
     */
    private static function bySchedule(array $schedules, bool $exact, string $task, string $delivery): self
    {
        return [] === $schedules
            ? new self(self::SCHEDULE, [self::NO_TIME_GIVEN], false, $task, $delivery)
            : new self(self::SCHEDULE, $schedules, $exact, $task, $delivery);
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

    /**
     * @return list<array{unit: string, on: string, at: string}>
     */
    private static function schedules(mixed $listed): array
    {
        $schedules = [];
        foreach (is_array($listed) ? $listed : [] as $item) {
            $unit = is_array($item) ? ($item['unit'] ?? null) : null;
            if (!is_string($unit) || !in_array($unit, self::UNITS, true)) {
                continue;
            }
            $on = is_scalar($item['on'] ?? null) ? strtolower(trim((string) $item['on'])) : '';
            $schedule = [
                'unit' => $unit,
                'on' => match ($unit) {
                    'week' => in_array($on, self::WEEKDAYS, true) ? $on : 'monday',
                    'month' => (string) max(1, min(31, (int) $on)),
                    default => '',
                },
                'at' => self::time($item['at'] ?? null) ?? ('hour' === $unit ? '00:00' : '08:00'),
            ];
            if (!in_array($schedule, $schedules, true)) {
                $schedules[] = $schedule;
            }
        }

        return array_slice($schedules, 0, self::MOST_SCHEDULES);
    }

    private static function time(mixed $at): ?string
    {
        return is_string($at) && 1 === preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($at), $time)
            ? sprintf('%02d:%s', (int) $time[1], $time[2])
            : null;
    }
}
