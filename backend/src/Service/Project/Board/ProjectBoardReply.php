<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Project\Item\ProjectItemInput;

/**
 * Reads the extraction's answer. The answer is written by a model from what
 * people said, so nothing in it is trusted: an entry that is not shaped as
 * asked is dropped, and the rest is still read. An answer that is no JSON
 * at all gives no entries.
 */
final class ProjectBoardReply
{
    /** The model's field names and the item field each one fills, per kind. */
    private const SPACED_MOMENT = '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})/';

    private const FIELDS = [
        ProjectItem::KIND_TASK => ['title' => 'title', 'detail' => 'detail', 'due' => 'dueAt', 'contact' => 'contact', 'waiting' => 'waiting'],
        ProjectItem::KIND_DATE => ['title' => 'title', 'detail' => 'detail', 'start' => 'startAt', 'end' => 'endAt', 'repeat' => 'rrule', 'contact' => 'contact'],
        ProjectItem::KIND_DECISION => ['title' => 'title', 'detail' => 'detail'],
        ProjectItem::KIND_COST => ['title' => 'title', 'detail' => 'detail', 'amount' => 'amount', 'estimated' => 'estimated'],
        ProjectItem::KIND_NOTE => ['title' => 'title', 'detail' => 'detail'],
    ];

    private function __construct()
    {
    }

    /**
     * @return list<ProjectBoardOp>
     */
    public static function parse(string $answer): array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        if (false === $start || false === $end || $end < $start) {
            return [];
        }
        $data = json_decode(substr($answer, $start, $end - $start + 1), true, 16);
        if (!\is_array($data) || !\is_array($data['items'] ?? null)) {
            return [];
        }

        $ops = [];
        foreach ($data['items'] as $entry) {
            $op = \is_array($entry) ? self::op($entry) : null;
            if (null !== $op) {
                $ops[] = $op;
            }
        }

        return $ops;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function op(array $entry): ?ProjectBoardOp
    {
        $op = $entry['op'] ?? null;
        $kind = $entry['kind'] ?? null;
        $said = $entry['said'] ?? null;
        $from = $entry['from'] ?? null;
        $ref = $entry['ref'] ?? null;
        if (!\in_array($op, ProjectBoardOp::OPS, true) || !\is_string($kind) || !isset(self::FIELDS[$kind])
            || !\in_array($said, ProjectBoardOp::SAID, true) || !\in_array($from, ProjectBoardOp::FROM, true)) {
            return null;
        }
        if (\is_string($ref) && 1 === preg_match('/^#?(\d{1,4})$/', trim($ref), $match)) {
            $ref = (int) $match[1];
        }
        $again = $entry['again'] ?? null;
        if (\is_string($again) && 1 === preg_match('/^[T#]?(\d{1,4})$/i', trim($again), $match)) {
            $again = (int) $match[1];
        }
        if (null !== $ref && (!\is_int($ref) || $ref < 1)) {
            return null;
        }
        // News about an item needs the item; a new item has none yet.
        if ((ProjectBoardOp::ADD === $op) !== (null === $ref)) {
            return null;
        }

        $fields = [];
        foreach (self::FIELDS[$kind] as $name => $field) {
            $value = $entry[$name] ?? null;
            if (null !== $value && '' !== $value) {
                // Some models write a time of day as "2027-03-19 09:00".
                $fields[$field] = \is_string($value) ? (string) preg_replace(self::SPACED_MOMENT, '$1T$2', $value) : $value;
            }
        }
        if (ProjectBoardOp::ADD === $op && !\is_string($fields['title'] ?? null)) {
            return null;
        }
        if (\is_string($fields['title'] ?? null)) {
            $fields['title'] = mb_substr(trim($fields['title']), 0, ProjectItemInput::TITLE_MAX);
        }
        if (\is_string($fields['detail'] ?? null)) {
            $fields['detail'] = mb_substr($fields['detail'], 0, ProjectItemInput::DETAIL_MAX);
        }
        if (\is_string($fields['contact'] ?? null)) {
            $fields['contact'] = mb_substr(trim($fields['contact']), 0, ProjectItemInput::CONTACT_MAX);
        }

        // A number that names no entry says nothing: the title is still compared.
        $again = ProjectBoardOp::ADD === $op && \is_int($again) && $again > 0 ? $again : null;

        return new ProjectBoardOp($op, $kind, $ref, $said, $from, \is_string($entry['quote'] ?? null) ? $entry['quote'] : '', $fields, $again);
    }
}
