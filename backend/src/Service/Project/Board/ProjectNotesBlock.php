<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Context\TokenEstimator;

/**
 * The notes of a project as every turn of its chats reads them (`05` §4):
 * one line each, the newest first, inside a frame no note can close. The
 * block never grows past the token budget it is given: a note that does
 * not fit is counted, not shown, and a shorter one after it still is.
 */
final class ProjectNotesBlock
{
    public const OPEN = '<project_notes>';

    public const CLOSE = '</project_notes>';

    private function __construct()
    {
    }

    /**
     * @param list<ProjectItem> $notes the notes to show, the newest first
     * @param int               $total how many confirmed notes the project holds
     */
    public static function render(string $intro, array $notes, int $total, int $maxTokens, TokenEstimator $estimator): string
    {
        $head = "\n\n".trim($intro)."\n".self::OPEN."\n";
        $foot = self::CLOSE."\n";
        $all = max($total, \count($notes));
        $shown = '';
        $count = 0;
        foreach ($notes as $note) {
            $line = '- '.self::line($note)."\n";
            if ($estimator->estimate($head.$shown.$line.self::more($all - $count - 1).$foot) > $maxTokens) {
                continue;
            }
            $shown .= $line;
            ++$count;
        }

        return 0 === $count ? '' : $head.$shown.self::more($all - $count).$foot;
    }

    private static function line(ProjectItem $note): string
    {
        $detail = ProjectBoardItemLine::text((string) $note->getDetail());

        return '"'.ProjectBoardItemLine::text($note->getTitle()).'"'.('' === $detail ? '' : ' · "'.$detail.'"');
    }

    private static function more(int $left): string
    {
        return $left > 0 ? '('.$left.' older notes, not shown here)'."\n" : '';
    }
}
