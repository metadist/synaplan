<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Which try of a watched file is next. It is kept as the reason of the queued
 * item: a message of an earlier try cannot start a later one before its time,
 * and a message that was lost is sent again for the same try.
 *
 * Interrupted means that a worker ended in the middle of the file. That is
 * remembered over the tries, because a file that stops a worker twice is
 * given up.
 */
final readonly class WatchTry
{
    public const LAST = 5;
    /** The try after the last one does no work: it says that the file could not be read. */
    public const GIVE_UP = self::LAST + 1;
    public const INTERRUPTED = 'interrupted';

    private const RETRY = 'retry';
    /** Seconds after each try. All shorter than an hour, after which a queued file is taken for lost. */
    private const PAUSES = [1 => 60, 2 => 300, 3 => 900, 4 => 2700];

    public function __construct(public int $number = 1, public bool $interrupted = false)
    {
    }

    public static function of(?string $reason): self
    {
        if (1 !== preg_match('/^('.self::RETRY.'|'.self::INTERRUPTED.')(?:_(\d+))?$/', $reason ?? '', $m)) {
            return new self();
        }

        return new self(max(1, min(self::GIVE_UP, (int) ($m[2] ?? 1))), self::INTERRUPTED === $m[1]);
    }

    public function reason(): ?string
    {
        if (1 === $this->number) {
            return $this->interrupted ? self::INTERRUPTED : null;
        }

        return ($this->interrupted ? self::INTERRUPTED : self::RETRY).'_'.$this->number;
    }

    /** The same try after its worker ended in the middle. The second time the file is given up. */
    public function afterAnInterruption(): self
    {
        return new self($this->interrupted ? self::GIVE_UP : $this->number, true);
    }

    /** How long to wait before the try after this one. */
    public static function pauseAfter(int $number): int
    {
        return self::PAUSES[$number] ?? 0;
    }
}
