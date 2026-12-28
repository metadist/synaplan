<?php

declare(strict_types=1);

namespace App\Service\Calendar;

/**
 * The names of a time zone a person, a browser or a project may give: every
 * name of the time zone database, today's and the older ones, and UTC. The
 * profile and the projects share this rule, so a zone one of them takes is
 * never dropped by the other. Chrome and Edge still say `Asia/Calcutta` and
 * `Europe/Kiev`, and on a Windows set to a plain offset `Etc/GMT-12`.
 *
 * A name is kept as it came and never turned into today's: whoever sent it
 * knows it, PHP knows both, and a program from before 2022 does not know
 * `Europe/Kyiv`. A calendar file describes the zone it names, for a program
 * that knows neither.
 *
 * An offset (`+05:30`) and an abbreviation the database does not list
 * (`IST`, `CEST`) are no names, though PHP builds a zone from them.
 */
final class TimeZoneName
{
    /** The clocks of two names are compared from 1970 on; before that the database tells some of them apart. */
    private const LAST_MOMENT = 0x7FFFFFFF;

    /** Zones with summer time that PHP reads as an abbreviation, a clock that never changes; the places the database links them to. */
    private const READ_AS_ABBREVIATION = [
        'CET' => 'Europe/Brussels',
        'EET' => 'Europe/Athens',
        'MET' => 'Europe/Brussels',
        'WET' => 'Europe/Lisbon',
    ];

    private function __construct()
    {
    }

    public static function isKnown(string $name): bool
    {
        return self::spelled($name) === $name;
    }

    /** The zone of a known name, null for any other. */
    public static function zone(?string $name): ?\DateTimeZone
    {
        return null !== $name && self::isKnown($name) ? new \DateTimeZone(self::READ_AS_ABBREVIATION[$name] ?? $name) : null;
    }

    /**
     * The name as the time zone database spells it, whatever its casing;
     * null when it is no known name.
     */
    public static function spelled(string $name): ?string
    {
        $listed = self::names()[strtolower($name)] ?? null;

        return null !== $listed && self::isZone($listed) ? $listed : null;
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
        $zones = [self::zone($one), self::zone($other)];
        if (null === $zones[0] || null === $zones[1] || (\in_array($one, $today, true) && \in_array($other, $today, true))) {
            return false;
        }

        return self::clock($zones[0]) === self::clock($zones[1]);
    }

    /**
     * A listed name PHP cannot build a zone from is no name. Only the one
     * asked for is tried, not the whole list.
     */
    private static function isZone(string $listed): bool
    {
        try {
            new \DateTimeZone($listed);
        } catch (\Exception) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, string> every listed name by its lower case
     */
    private static function names(): array
    {
        static $names = null;
        if (null === $names) {
            $names = ['utc' => 'UTC'];
            foreach (\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC) as $name) {
                // Every name of the database begins with a capital. A PHP that
                // reads the zones of the system lists the files beside them
                // too (`leapseconds`, `tzdata.zi`, `localtime`).
                if (ctype_upper($name[0])) {
                    $names[strtolower($name)] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * @return list<array{0: int, 1: int}> from when on the clock is how far from UTC
     */
    private static function clock(\DateTimeZone $zone): array
    {
        return array_map(
            static fn (array $change): array => [$change['ts'], $change['offset']],
            // An abbreviation (`GMT`, `EST`) has no list of changes.
            $zone->getTransitions(0, self::LAST_MOMENT) ?: [['ts' => 0, 'offset' => $zone->getOffset(new \DateTimeImmutable('@0'))]],
        );
    }
}
