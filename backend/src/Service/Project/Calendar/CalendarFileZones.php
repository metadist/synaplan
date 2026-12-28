<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Service\Calendar\TimeZoneName;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\TimeZoneUtil;

/**
 * The time zones a calendar file names. A name of the time zone database, a
 * Windows name and one with a prefix are looked up; for any other name the
 * file's own description says how far the clock was from UTC at that moment.
 */
final class CalendarFileZones
{
    /** How far a clock goes back: an hour, on Lord Howe Island half of one. */
    private const CLOCK_STEPS = [3600, 1800];

    /** @var array<string, \DateTimeZone|null> */
    private array $named = [];

    /** @var array<string, Component>|null */
    private ?array $described = null;

    /** @var array<string, CalendarZoneClock|null> by the name of a zone the file describes; null when the description cannot be followed */
    private array $clocks = [];

    /** @var array<string, array{at: \DateTimeImmutable, zone: \DateTimeZone, known: bool}> a series asks for the same written time at every step */
    private array $moments = [];

    public function __construct(
        private readonly VCalendar $calendar,
        private readonly \DateTimeZone $default,
        private readonly CalendarFileSteps $steps,
    ) {
    }

    /**
     * The moment a written time stands for.
     *
     * @return array{at: \DateTimeImmutable, zone: \DateTimeZone, known: bool} `at` in that zone; `known` is false when nobody knows the zone it names
     *
     * @throws CalendarFileRefused
     */
    public function moment(string $written, ?string $tzid): array
    {
        $tzid = trim((string) $tzid);

        return $this->moments[$written."\n".$tzid] ??= $this->read($written, $tzid);
    }

    /**
     * @return array{at: \DateTimeImmutable, zone: \DateTimeZone, known: bool}
     */
    private function read(string $written, string $tzid): array
    {
        if (str_ends_with($written, 'Z')) {
            $utc = new \DateTimeZone('UTC');

            return ['at' => DateTimeParser::parseDateTime($written, $utc), 'zone' => $utc, 'known' => true];
        }
        $zone = '' === $tzid ? $this->default : $this->byName($tzid);
        if (null !== $zone) {
            return ['at' => self::firstOf(DateTimeParser::parseDateTime($written, $zone)), 'zone' => $zone, 'known' => true];
        }
        $offset = $this->offset($tzid, DateTimeParser::parseDateTime($written));
        $zone = $offset ?? $this->default;

        return ['at' => self::firstOf(DateTimeParser::parseDateTime($written, $zone)), 'zone' => $zone, 'known' => null !== $offset];
    }

    /**
     * The hour that comes twice when the clocks go back means the first one
     * (RFC 5545, 3.3.5); PHP takes the second.
     */
    public static function firstOf(\DateTimeImmutable $at): \DateTimeImmutable
    {
        foreach (self::CLOCK_STEPS as $seconds) {
            $earlier = $at->setTimestamp($at->getTimestamp() - $seconds);
            if ($earlier->format('Y-m-d H:i:s') === $at->format('Y-m-d H:i:s')) {
                return $earlier;
            }
        }

        return $at;
    }

    private function byName(string $tzid): ?\DateTimeZone
    {
        if (\array_key_exists($tzid, $this->named)) {
            return $this->named[$tzid];
        }
        $tries = [$tzid];
        // "/mozilla.org/20050126_1/Europe/Berlin", "/softwarestudio.org/Tzfile/America/New_York"
        if (1 === preg_match('~/([A-Z][A-Za-z_]+(?:/[A-Z][A-Za-z_-]+){1,2})$~', $tzid, $match)) {
            $tries[] = $match[1];
            $tries[] = substr($match[1], (int) strpos($match[1], '/') + 1);
        }
        foreach ($tries as $try) {
            // The library misses some older names, `Europe/Kiev` among them.
            if (TimeZoneName::isKnown($try)) {
                return $this->named[$tzid] = new \DateTimeZone($try);
            }
            try {
                return $this->named[$tzid] = TimeZoneUtil::getTimeZone($try, $try === $tzid ? $this->calendar : null, true);
            } catch (\Throwable) {
                continue;
            }
        }

        return $this->named[$tzid] = null;
    }

    /** How far the clock of a zone the file describes itself was from UTC at a local time. */
    private function offset(string $tzid, \DateTimeImmutable $local): ?\DateTimeZone
    {
        if (!\array_key_exists($tzid, $this->clocks)) {
            $zone = $this->described()[$tzid] ?? null;
            $this->clocks[$tzid] = null === $zone ? null : CalendarZoneClock::of($zone);
        }

        return $this->clocks[$tzid]?->at($local, $this->steps);
    }

    /** @return array<string, Component> */
    private function described(): array
    {
        if (null === $this->described) {
            $this->described = [];
            foreach ($this->calendar->select('VTIMEZONE') as $zone) {
                if ($zone instanceof Component) {
                    $this->described[(string) $zone->__get('TZID')] ??= $zone;
                }
            }
        }

        return $this->described;
    }
}
