<?php

declare(strict_types=1);

namespace App\Service\Project\Calendar;

use App\Service\Project\Item\ProjectItemInput;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The words a date from a calendar file gets on the board: its title, and
 * its detail with what the board could not take over as it was written.
 */
final readonly class CalendarEventText
{
    private const DOMAIN = 'project_calendar';

    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function title(CalendarEvent $event, string $locale): string
    {
        return '' !== $event->words->title ? $event->words->title : $this->say('untitled', $locale);
    }

    /**
     * What has to be known about the date comes first: a long description
     * is cut, the note is not.
     *
     * @param \DateTimeImmutable|null $replaces the start of the day of a series this date takes the place of
     */
    public function detail(CalendarEvent $event, ?\DateTimeImmutable $replaces, \DateTimeZone $zone, string $locale): ?string
    {
        $notes = [];
        if (null !== $replaces) {
            $notes[] = $this->say('replaces', $locale, ['%day%' => $this->day($replaces, $event->span->allDay, $zone, $locale)]);
        } elseif ($event->fromSeries || null !== $event->occurrence) {
            $notes[] = $this->say('series', $locale);
        }
        if (!$event->span->zoneKnown) {
            $notes[] = $this->say('zone', $locale);
        }
        $text = trim(implode(' ', $notes)."\n".$event->words->detail);
        if ('' === $text) {
            return null;
        }

        return mb_strlen($text) > ProjectItemInput::DETAIL_MAX ? rtrim(mb_substr($text, 0, ProjectItemInput::DETAIL_MAX - 1)).'…' : $text;
    }

    private function day(\DateTimeImmutable $at, bool $allDay, \DateTimeZone $zone, string $locale): string
    {
        return ($allDay ? $at : $at->setTimezone($zone))->format($this->say('day', $locale));
    }

    /** @param array<string, string> $with */
    private function say(string $key, string $locale, array $with = []): string
    {
        return $this->translator->trans('project_calendar.'.$key, $with, self::DOMAIN, $locale);
    }
}
