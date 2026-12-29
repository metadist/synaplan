<?php

declare(strict_types=1);

namespace App\Service\Project\Brief;

use App\Entity\ProjectItem;
use App\Entity\ProjectItemLog;
use App\Repository\ProjectItemLogRepository;
use App\Repository\ProjectItemRepository;
use App\Service\Project\Board\ProjectBoardItemLine;

/**
 * What a project's notes said before the person deleted or corrected them.
 * The chats still hold those sentences, and the brief is written from the
 * chats, so every writing of the brief is told what no longer holds. The
 * source is the log of the board; nothing is stored twice.
 *
 * A text that stands in the notes now is never stale: a note that was put
 * back, or written again, holds.
 */
final readonly class ProjectStaleNotes
{
    /** The changes that can take a sentence out of the notes. */
    private const ACTIONS = [
        ProjectItemLog::ACTION_UPDATED,
        ProjectItemLog::ACTION_DROPPED,
        ProjectItemLog::ACTION_ACCEPTED,
        ProjectItemLog::ACTION_UNDONE,
    ];

    /** How far back the log is read, newest first. */
    private const ROWS = 200;

    /** A safety stop for the size of the call: the oldest texts are left out first. */
    private const MAX_CHARS = 8000;

    public function __construct(
        private ProjectItemLogRepository $logs,
        private ProjectItemRepository $items,
    ) {
    }

    /** Whether this change may have taken a confirmed note's text away. A proposal was never a fact, so turning it down is none. */
    public static function touches(ProjectItemLog $row, ?ProjectItem $item): bool
    {
        return $item instanceof ProjectItem
            && ProjectItem::KIND_NOTE === $item->getKind()
            && \in_array($row->getAction(), self::ACTIONS, true)
            && ProjectItem::STATE_OPEN === ($row->getBefore()['state'] ?? null);
    }

    /**
     * @return array{lines: list<string>, latest: int|null} what no longer holds, the newest first, and the newest change behind it
     */
    public function of(int $projectId, int $viewerId): array
    {
        $rows = $this->logs->ofKind($projectId, ProjectItem::KIND_NOTE, self::ACTIONS, self::ROWS);
        if ([] === $rows) {
            return ['lines' => [], 'latest' => null];
        }
        $items = [];
        foreach ($this->items->visibleByIds($projectId, $viewerId, array_values(array_unique(array_map(static fn (ProjectItemLog $row): int => $row->getItemId(), $rows)))) as $item) {
            $items[(int) $item->getId()] = $item;
        }
        $holds = [];
        foreach ($this->items->listVisible($projectId, $viewerId, ProjectItem::KIND_NOTE, ProjectItem::STATE_OPEN, false) as $note) {
            $holds[self::key(self::text($note->getTitle(), $note->getDetail()))] = true;
        }

        $lines = [];
        $chars = 0;
        $latest = null;
        foreach ($rows as $row) {
            $item = $items[$row->getItemId()] ?? null;
            if (null === $item || !self::touches($row, $item)) {
                continue;
            }
            $latest ??= $row->getId();
            $before = $row->getBefore() ?? [];
            $old = self::text((string) ($before['title'] ?? ''), \is_string($before['detail'] ?? null) ? $before['detail'] : null);
            $key = self::key($old);
            if (isset($holds[$key]) || isset($lines[$key])) {
                continue;
            }
            $line = '- '.$old.(ProjectItem::STATE_OPEN === $item->getState() ? ' · now: '.self::text($item->getTitle(), $item->getDetail()) : '');
            $chars += mb_strlen($line);
            if ($chars > self::MAX_CHARS) {
                break;
            }
            $lines[$key] = $line;
        }

        return ['lines' => array_values($lines), 'latest' => $latest];
    }

    private static function text(string $title, ?string $detail): string
    {
        $detail = ProjectBoardItemLine::text((string) $detail);

        return '"'.ProjectBoardItemLine::text($title).'"'.('' === $detail ? '' : ' "'.$detail.'"');
    }

    private static function key(string $text): string
    {
        return mb_strtolower($text);
    }
}
