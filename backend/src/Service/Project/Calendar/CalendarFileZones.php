<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\Recur\RRuleIterator;
use Sabre\VObject\TimeZoneUtil;

/**
 * The time zones a calendar file names. A name of the time zone database, a
 * Windows name and one with a prefix are looked up; for any other name the
 * file's own description says how far the clock was from UTC at that moment.
 */
final class CalendarFileZones
{
    /** A zone the file describes changes its clock twice a year at most; older than this is not a calendar. */
    private const MAX_CHANGES = 400;

    /** How far a clock goes back: an hour, on Lord Howe Island half of one. */
    private const CLOCK_STEPS = [3600, 1800];

    /** @var array<string, \DateTimeZone|null> */
    private array $named = [];

    /** @var array<string, Component>|null */
    private ?array $described = null;

    public function __construct(private readonly VCalendar $calendar, private readonly \DateTimeZone $default)
    {
    }

    /**
     * The moment a written time stands for.
     *
     * @return array{at: \DateTimeImmutable, zone: \DateTimeZone, known: bool} `at` in that zone; `known` is false when nobody knows the zone it names
     */
    public function moment(string $written, ?string $tzid): array
    {
        if (str_ends_with($written, 'Z')) {
            $utc = new \DateTimeZone('UTC');

            return ['at' => DateTimeParser::parseDateTime($written, $utc), 'zone' => $utc, 'known' => true];
        }
        $tzid = trim((string) $tzid);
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
        $zone = $this->described()[$tzid] ?? null;
        if (null === $zone) {
            return null;
        }
        $latest = null;
        $offset = null;
        foreach ([...$zone->select('STANDARD'), ...$zone->select('DAYLIGHT')] as $observance) {
            if (!$observance instanceof Component) {
                continue;
            }
            $to = (string) $observance->__get('TZOFFSETTO');
            if (1 !== preg_match('/^[+-](0\d|1[0-4])[0-5]\d/', $to)) {
                return null;
            }
            $onset = $this->lastOnset($observance, $local);
            if (null !== $onset && (null === $latest || $onset > $latest)) {
                [$latest, $offset] = [$onset, substr($to, 0, 3).':'.substr($to, 3, 2)];
            }
        }

        return null === $offset ? null : new \DateTimeZone($offset);
    }

    private function lastOnset(Component $observance, \DateTimeImmutable $local): ?\DateTimeImmutable
    {
        $start = DateTimeParser::parseDateTime(rtrim((string) $observance->__get('DTSTART'), 'Z'));
        $rule = (string) $observance->__get('RRULE');
        if ($start > $local) {
            return null;
        }
        if (1 !== preg_match('/^FREQ=YEARLY;/', $rule)) {
            return $start;
        }
        $last = $start;
        $onsets = new RRuleIterator($rule, $start);
        for ($i = 0; $i < self::MAX_CHANGES && $onsets->valid() && $onsets->current() <= $local; ++$i) {
            $last = \DateTimeImmutable::createFromInterface($onsets->current());
            $onsets->next();
        }

        return $last;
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
