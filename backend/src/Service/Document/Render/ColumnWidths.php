<?php

declare(strict_types=1);

namespace App\Service\Document\Render;

use App\Service\Document\Model\CellModel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * How wide the columns of a sheet have to be. A number or a day that does not
 * fit shows as `###`; a text only runs on into the next cell when that is empty.
 */
final class ColumnWidths
{
    /** A column nobody has changed, in digits. */
    public const USUAL = 9;
    private const MOST = 60;
    /** A sheet has no more columns. */
    public const LAST = 16_384;

    /** In a cell without a format, a number that does not fit is rounded. */
    private const PLAIN_NUMBER = 11;

    /** @var array<int, float> by the number of the column */
    private array $widths = [];

    /**
     * @param array<string, CellModel>                          $cells
     * @param callable(string, CellModel): (scalar|object|null) $shown what the cell at that address shows, before its format
     */
    public function __construct(array $cells, callable $shown)
    {
        foreach ($cells as $address => $cell) {
            [$column, $row] = Coordinate::indexesFromString($address);
            $value = $shown($address, $cell);
            if (!\is_scalar($value) || '' === $value) {
                continue;
            }
            $isText = \is_string($value);
            $next = $column < self::LAST ? $cells[Coordinate::stringFromColumnIndex($column + 1).$row] ?? null : null;
            if ($isText && (null === $next || (\in_array($next->value, [null, ''], true) && '' === (string) $next->formula))) {
                continue;
            }
            $this->widths[$column] = max($this->widths[$column] ?? 0.0, self::width($value, $cell, $isText));
        }
    }

    public function of(int $column): float
    {
        return min(self::MOST, max(self::USUAL, $this->widths[$column] ?? 0.0));
    }

    /** @return array<int, float> the columns that need more than the usual width */
    public function wide(): array
    {
        return array_filter(array_map($this->of(...), array_combine(array_keys($this->widths), array_keys($this->widths))), static fn (float $width): bool => $width > self::USUAL);
    }

    private static function width(string|int|float|bool $value, CellModel $cell, bool $isText): float
    {
        $format = $cell->numberFormat ?? NumberFormat::FORMAT_GENERAL;
        $text = $isText ? (string) $value : NumberFormat::toFormattedString($value, $format);
        $signs = max(array_map(mb_strwidth(...), explode("\n", $text)));
        if (!$isText && NumberFormat::FORMAT_GENERAL === $format) {
            $signs = min(self::PLAIN_NUMBER, $signs);
        }

        // Some room at both sides, and bold signs are wider.
        return ceil($signs * (true === $cell->style?->bold ? 1.15 : 1.05)) + 2;
    }
}
