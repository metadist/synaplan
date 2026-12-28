<?php

declare(strict_types=1);

namespace App\Service\Calendar;

/**
 * The names of a time zone a person, a browser or a project may give: every
 * place of the time zone database, by today's name or by an older one, and
 * UTC. Chrome and Edge still say `Asia/Calcutta` and `Europe/Kiev`.
 *
 * A name is kept as it came and never turned into today's: whoever sent it
 * knows it, PHP knows both, and a program from before 2022 does not know
 * `Europe/Kyiv`. A calendar file describes the zone it names, for a program
 * that knows neither.
 *
 * No place, and so no name here: an offset (`+05:30`, `Etc/GMT-5`), an
 * abbreviation (`EST`), `GMT`, and a country or a part of one (`Japan`,
 * `US/Eastern`).
 */
final class TimeZoneName
{
    /** The clocks of two names are compared from 1970 on; before that the database tells some of them apart. */
    private const LAST_MOMENT = 0x7FFFFFFF;

    private function __construct()
    {
    }

    public static function isKnown(string $name): bool
    {
        return self::spelled($name) === $name;
    }

    /**
     * The name as the time zone database spells it, whatever its casing;
     * null when it is no known name.
     */
    public static function spelled(string $name): ?string
    {
        return self::names()[strtolower($name)] ?? null;
    }

    /**
     * Whether two known names mean one zone: they are equal, or one is an
     * older name and the clocks of both agree. Two of today's names are two
     * zones, even where their clocks agree.
     */
    public static function isSameZone(string $one, string $other): bool
    {
        if ($one === $other) {
            return true;
        }
        $today = \DateTimeZone::listIdentifiers();
        if (!self::isKnown($one) || !self::isKnown($other) || (\in_array($one, $today, true) && \in_array($other, $today, true))) {
            return false;
        }

        return self::clock($one) === self::clock($other);
    }

    /**
     * @return array<string, string> every known name by its lower case
     */
    private static function names(): array
    {
        static $names = null;
        if (null === $names) {
            $names = $regions = [];
            foreach (\DateTimeZone::listIdentifiers() as $name) {
                $names[strtolower($name)] = $name;
                $regions[self::region($name)] = true;
            }
            foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $name) {
                if (str_contains($name, '/') && isset($regions[self::region($name)])) {
                    $names[strtolower($name)] = $name;
                }
            }
        }

        return $names;
    }

    /** `Asia` of `Asia/Calcutta`: an older name is a place when today's names have its region. */
    private static function region(string $name): string
    {
        return explode('/', $name, 2)[0];
    }

    /**
     * @return list<array{0: int, 1: int}> from when on the clock is how far from UTC
     */
    private static function clock(string $name): array
    {
        return array_map(
            static fn (array $change): array => [$change['ts'], $change['offset']],
            (new \DateTimeZone($name))->getTransitions(0, self::LAST_MOMENT) ?: [],
        );
    }
}
