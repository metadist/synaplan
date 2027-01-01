<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use App\Service\Document\Model\CellModel;
use App\Service\Document\Model\SheetModel;
use App\Service\Document\Model\StyleModel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * How a changed cell looks: as before, or like its neighbours when it is new,
 * with what the tools asked for.
 */
final readonly class CellLooks
{
    /** @var array<int, true> the columns with content before the change */
    private array $used;

    public function __construct(
        private CellStyles $styles,
        private SheetCells $cells,
        ?SheetModel $before,
    ) {
        $used = [];
        foreach ($before->cells ?? [] as $address => $cell) {
            if (null !== $cell->value || null !== $cell->formula) {
                $used[Coordinate::indexesFromString($address)[0]] = true;
            }
        }
        $this->used = $used;
    }

    public function of(int $column, int $row, ?CellModel $was, ?CellModel $is): int
    {
        if (null !== $was) {
            return $this->styles->with(
                $this->cells->styleOf($column, $row),
                null !== $is && $is->numberFormat !== $was->numberFormat ? $is->numberFormat ?? 'General' : null,
                self::change($was->style, $is?->style),
            );
        }

        return $this->styles->with($this->start($column, $row, null !== $is?->formula), $is?->numberFormat, $is?->style);
    }

    private function start(int $column, int $row, bool $isFormula): int
    {
        $isNewColumn = !isset($this->used[$column]);
        $left = $isNewColumn && $column > 1 ? $this->cells->styleOf($column - 1, $row) : 0;
        if ($this->cells->has($column, $row) || 0 !== $left) {
            $style = $this->cells->has($column, $row) ? $this->cells->styleOf($column, $row) : $left;

            // A price next to a number of pieces: the look fits, the currency does not.
            return $isNewColumn && !$isFormula && 0 !== $style && !$this->styles->isHeading($style) ? $this->styles->with($style, 'General', null) : $style;
        }
        $around = $this->cells->styleAround($column, $row);

        return 0 !== $around || $isNewColumn ? $around : $this->above($column, $row);
    }

    /** Like the lines above, also when every other one has a colour. The first line below a heading starts new. */
    private function above(int $column, int $row): int
    {
        [$first, $second, $third] = array_map(fn (int $up): ?int => $row > $up && $this->cells->has($column, $row - $up) ? $this->cells->styleOf($column, $row - $up) : null, [1, 2, 3]);
        if (null === $first) {
            return 0;
        }
        if (null !== $second && $first !== $second && $first === $third) {
            return $second;
        }

        return $first === $second || !$this->styles->isHeading($first) ? $first : 0;
    }

    /** What the tools asked for since the file was opened. */
    private static function change(?StyleModel $was, ?StyleModel $is): ?StyleModel
    {
        return $was?->toArray() === $is?->toArray() ? null : $is;
    }
}
