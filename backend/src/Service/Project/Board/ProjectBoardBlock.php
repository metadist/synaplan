<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;
use App\Service\Context\TokenEstimator;

/**
 * The board of a project as every turn of its chats reads it (§0 #108,
 * #115): the confirmed items, one line each, inside a frame the items
 * cannot close. The block never grows past the token budget it is given:
 * an item that does not fit is counted, not shown, and a shorter one after
 * it still is.
 */
final class ProjectBoardBlock
{
    public const OPEN = '<project_board>';

    public const CLOSE = '</project_board>';

    private function __construct()
    {
    }

    /**
     * @param list<ProjectItem> $items    the items to show, the most important first
     * @param int               $total    how many confirmed items the board holds
     * @param string|null       $currency the ISO 4217 code of the project's costs
     */
    public static function render(string $intro, \DateTimeImmutable $now, \DateTimeZone $zone, array $items, int $total, int $maxTokens, TokenEstimator $estimator, ?string $currency = null): string
    {
        $head = "\n\n".trim($intro)."\n".'Today: '.$now->setTimezone($zone)->format('l, Y-m-d').' ('.$zone->getName().")\n".self::OPEN."\n";
        $foot = self::CLOSE."\n";
        $all = max($total, \count($items));
        $shown = '';
        $count = 0;
        foreach ($items as $item) {
            $line = '- '.ProjectBoardItemLine::of($item, $zone, self::state($item), $currency)."\n";
            if ($estimator->estimate($head.$shown.$line.self::more($all - $count - 1).$foot) > $maxTokens) {
                continue;
            }
            $shown .= $line;
            ++$count;
        }
        if (0 === $count) {
            return '';
        }

        return $head.$shown.self::more($all - $count).$foot;
    }

    /**
     * "Open" means "still to do" for a task or a date only. A decision that
     * stands and a cost that is recorded are stored as open too, and a
     * model reads that word as "not decided yet" or "not paid yet".
     */
    private static function state(ProjectItem $item): ?string
    {
        if (ProjectItem::STATE_OPEN !== $item->getState()) {
            return null;
        }

        return match ($item->getKind()) {
            ProjectItem::KIND_DECISION => 'decided',
            ProjectItem::KIND_COST => 'recorded',
            default => null,
        };
    }

    private static function more(int $left): string
    {
        return $left > 0 ? '('.$left.' more on the board, not shown here)'."\n" : '';
    }
}
