<?php

declare(strict_types=1);

namespace App\Service\Project\Item;

use App\Entity\ProjectItem;
use App\Model\ProjectItemEvent;

/**
 * The changeable fields of an item as plain values, for the `before` of a
 * log row, and the way back from such a row. Times are ISO 8601 in UTC.
 *
 * @phpstan-import-type ProposedChange from ProjectItem
 */
final class ProjectItemSnapshot
{
    /**
     * @return array<string, mixed>
     */
    public static function of(ProjectItem $item): array
    {
        return [
            'state' => $item->getState(),
            'parentId' => $item->getParentId(),
            'sort' => $item->getSort(),
            'waitingSince' => self::time($item->getWaitingSince()),
            'title' => $item->getTitle(),
            'detail' => $item->getDetail(),
            'startAt' => self::time($item->getStartAt()),
            'endAt' => self::time($item->getEndAt()),
            'allDay' => $item->isAllDay(),
            'rrule' => $item->getRrule(),
            'place' => $item->getPlace(),
            'contact' => $item->getContact(),
            'amount' => $item->getAmount(),
            'estimated' => $item->isEstimated(),
            'proposedChange' => $item->getProposedChange(),
            ...(ProjectItem::SOURCE_FILE === $item->getSourceKind() ? ['sourceFileId' => $item->getSourceId()] : []),
            ...(null === $item->getSourceUid() ? [] : ['sourceEvent' => [
                'occurrence' => self::time($item->getSourceOccurrence()),
                'version' => $item->getSourceVersion(),
                'organizer' => $item->getSourceOrganizer(),
                'refused' => $item->getSourceRefused(),
            ]]),
        ];
    }

    /**
     * Puts an item back to what a log row's `before` holds. A field the row
     * does not hold stays as it is.
     *
     * @param array<string, mixed> $before
     */
    public static function restore(ProjectItem $item, array $before): void
    {
        foreach ($before as $field => $value) {
            match ($field) {
                'state' => \is_string($value) ? $item->setState($value) : null,
                'parentId' => $item->setParentId(\is_int($value) ? $value : null),
                'sort' => $item->setSort(\is_int($value) ? $value : null),
                'waitingSince' => $item->setWaitingSince(self::read($value)),
                'title' => \is_string($value) ? $item->setTitle($value) : null,
                'detail' => $item->setDetail(\is_string($value) ? $value : null),
                'startAt' => $item->setStartAt(self::read($value)),
                'endAt' => $item->setEndAt(self::read($value)),
                'allDay' => $item->setAllDay(true === $value),
                'rrule' => $item->setRrule(\is_string($value) ? $value : null),
                'place' => $item->setPlace(\is_string($value) ? $value : null),
                'contact' => $item->setContact(\is_string($value) ? $value : null),
                'amount' => $item->setAmount(\is_string($value) ? $value : null),
                'estimated' => $item->setEstimated(true === $value),
                'proposedChange' => $item->setProposedChange(self::change($value)),
                'sourceFileId' => ProjectItem::SOURCE_FILE === $item->getSourceKind() ? $item->setSourceId(\is_int($value) ? $value : null) : null,
                'sourceEvent' => \is_array($value) ? self::restoreEvent($item, $value) : null,
                default => null,
            };
        }
    }

    /**
     * @return ProposedChange|null
     */
    public static function change(mixed $value): ?array
    {
        if (!\is_array($value) || !\is_array($value['fields'] ?? null) || !\is_int($value['stage'] ?? null) || !\is_int($value['messageId'] ?? null)) {
            return null;
        }
        $fields = [];
        foreach ($value['fields'] as $name => $field) {
            $fields[(string) $name] = $field;
        }

        $change = ['fields' => $fields, 'stage' => $value['stage'], 'messageId' => $value['messageId']];

        $event = ProjectItemEvent::fromArray($value['event'] ?? null);
        $behind = array_values(array_filter(array_map(self::change(...), \is_array($value['behind'] ?? null) ? $value['behind'] : [])));

        return [
            ...$change,
            ...(\is_int($value['fileId'] ?? null) ? ['fileId' => $value['fileId']] : []),
            ...(null === $event ? [] : ['event' => $event->toArray()]),
            ...([] === $behind ? [] : ['behind' => $behind]),
        ];
    }

    /** @param array<mixed> $event */
    private static function restoreEvent(ProjectItem $item, array $event): void
    {
        $text = static fn (string $field): ?string => \is_string($event[$field] ?? null) ? $event[$field] : null;
        $item->restoreSourceEvent(self::read($text('occurrence')), $text('version'), $text('organizer'), $text('refused'));
    }

    private static function read(mixed $at): ?\DateTimeImmutable
    {
        return \is_string($at) ? new \DateTimeImmutable($at) : null;
    }

    private static function time(?\DateTimeImmutable $at): ?string
    {
        return $at?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }
}
