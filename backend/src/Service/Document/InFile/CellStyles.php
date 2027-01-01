<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use App\Service\Document\Model\StyleModel;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/** The looks of a workbook. A cell points to one by its number; a new one goes to the end, so no other cell changes. */
final class CellStyles
{
    /** The numbers below are kept for the formats every program knows. */
    private const FIRST_OWN_FORMAT = 164;

    /** @var array<string, \DOMElement> the lists of the file by their name */
    private array $lists = [];

    /** @var array<string, int> */
    private array $made = [];
    private bool $isChanged = false;

    public function __construct(private readonly \DOMDocument $styles)
    {
        foreach ($styles->documentElement->childNodes ?? [] as $list) {
            if ($list instanceof \DOMElement) {
                $this->lists[(string) $list->localName] = $list;
            }
        }
        foreach (['cellXfs' => 'xf', 'fonts' => 'font', 'fills' => 'fill'] as $list => $entry) {
            $entries = $this->lists[$list]->childNodes ?? throw new NotInFileException('The styles of the file are not complete');
            // Two versions of one entry, for two programs: then the numbers are not the places in the list.
            if (array_any(iterator_to_array($entries, false), static fn (\DOMNode $child): bool => $child instanceof \DOMElement && $entry !== $child->localName)) {
                throw new NotInFileException('The styles of the file have more than one version');
            }
        }
    }

    /** The number of the same look with that format and those changes. */
    public function with(int $style, ?string $format, ?StyleModel $change): int
    {
        if (null === $format && null === $change) {
            return $style;
        }
        $key = $style.'|'.$format.'|'.json_encode($change?->toArray());
        if (isset($this->made[$key])) {
            return $this->made[$key];
        }
        $look = $this->copy('cellXfs', $style);
        if (null !== $format) {
            $this->point($look, 'numFmtId', $this->format($format), 'applyNumberFormat');
        }
        if (null !== $change?->bold || null !== $change?->italic || null !== $change?->color) {
            $this->point($look, 'fontId', $this->font((int) $look->getAttribute('fontId'), $change), 'applyFont');
        }
        if (null !== $change?->fill) {
            $this->point($look, 'fillId', $this->fill($change->fill), 'applyFill');
        }
        if (null !== $change?->align) {
            $alignment = self::child($look, 'alignment') ?? $look->insertBefore(WorkbookPackage::element($look, 'alignment'), $look->firstChild);
            \assert($alignment instanceof \DOMElement);
            $alignment->setAttribute('horizontal', $change->align);
            $look->setAttribute('applyAlignment', '1');
        }

        return $this->made[$key] = $this->add('cellXfs', $look);
    }

    /** Bold or written in white, as the first line of a table mostly is. Every other line of it may have a light colour. */
    public function isHeading(int $style): bool
    {
        $look = self::nth($this->lists['cellXfs'], $style);
        $font = null === $look ? null : self::nth($this->lists['fonts'], (int) $look->getAttribute('fontId'));
        $bold = null === $font ? null : self::child($font, 'b');
        $color = null === $font ? null : self::child($font, 'color');

        return (null !== $bold && !\in_array($bold->getAttribute('val'), ['0', 'false'], true))
            || '0' === $color?->getAttribute('theme') || str_ends_with(strtoupper($color?->getAttribute('rgb') ?? ''), 'FFFFFF');
    }

    /** The code of the format a cell with that look shows its number in. */
    public function formatOf(int $style): string
    {
        $number = (int) self::nth($this->lists['cellXfs'], $style)?->getAttribute('numFmtId');
        foreach ($this->lists['numFmts']->childNodes ?? [] as $format) {
            if ($format instanceof \DOMElement && $number === (int) $format->getAttribute('numFmtId')) {
                return $format->getAttribute('formatCode');
            }
        }

        return NumberFormat::builtInFormatCode($number);
    }

    public function isChanged(): bool
    {
        return $this->isChanged;
    }

    private function format(string $code): int
    {
        $known = 'General' === $code ? 0 : NumberFormat::builtInFormatCodeIndex($code);
        if (false !== $known) {
            return (int) $known;
        }
        $last = self::FIRST_OWN_FORMAT - 1;
        foreach ($this->lists['numFmts']->childNodes ?? [] as $format) {
            if ($format instanceof \DOMElement) {
                if ($code === $format->getAttribute('formatCode')) {
                    return (int) $format->getAttribute('numFmtId');
                }
                $last = max($last, (int) $format->getAttribute('numFmtId'));
            }
        }
        $root = $this->styles->documentElement;
        \assert($root instanceof \DOMElement);
        if (!isset($this->lists['numFmts'])) {
            $this->lists['numFmts'] = WorkbookPackage::element($root, 'numFmts');
            $root->insertBefore($this->lists['numFmts'], $root->firstChild);
        }
        $own = WorkbookPackage::element($root, 'numFmt');
        $own->setAttribute('numFmtId', (string) ($last + 1));
        $own->setAttribute('formatCode', $code);
        $this->add('numFmts', $own);

        return $last + 1;
    }

    private function font(int $number, StyleModel $change): int
    {
        $font = $this->copy('fonts', $number);
        foreach (['i' => $change->italic, 'b' => $change->bold] as $name => $isOn) {
            if (null !== $isOn) {
                $old = self::child($font, $name);
                $old?->parentNode?->removeChild($old);
                if ($isOn) {
                    $font->insertBefore(WorkbookPackage::element($font, $name), $font->firstChild);
                }
            }
        }
        if (null !== $change->color) {
            $color = WorkbookPackage::element($font, 'color');
            $color->setAttribute('rgb', self::rgb($change->color));
            $old = self::child($font, 'color');
            $font->insertBefore($color, $old ?? self::child($font, 'sz')?->nextSibling);
            $old?->parentNode?->removeChild($old);
        }

        return $this->add('fonts', $font);
    }

    private function fill(string $color): int
    {
        $fill = WorkbookPackage::element($this->lists['fills'], 'fill');
        $pattern = WorkbookPackage::element($fill, 'patternFill');
        $pattern->setAttribute('patternType', 'solid');
        $front = WorkbookPackage::element($fill, 'fgColor');
        $front->setAttribute('rgb', self::rgb($color));
        $pattern->appendChild($front);
        $fill->appendChild($pattern);

        return $this->add('fills', $fill);
    }

    private function copy(string $list, int $number): \DOMElement
    {
        $copy = (self::nth($this->lists[$list], $number) ?? throw new NotInFileException('A cell has a look that is not in the file'))->cloneNode(true);
        \assert($copy instanceof \DOMElement);

        return $copy;
    }

    private function add(string $list, \DOMElement $entry): int
    {
        $this->lists[$list]->appendChild($entry);
        $number = -1;
        foreach ($this->lists[$list]->childNodes as $child) {
            $number += $child instanceof \DOMElement ? 1 : 0;
        }
        $this->lists[$list]->setAttribute('count', (string) ($number + 1));
        $this->isChanged = true;

        return $number;
    }

    private function point(\DOMElement $look, string $to, int $number, string $flag): void
    {
        $look->setAttribute($to, (string) $number);
        $look->setAttribute($flag, '1');
    }

    private static function rgb(string $color): string
    {
        return 'FF'.strtoupper(ltrim($color, '#'));
    }

    private static function nth(\DOMElement $list, int $number): ?\DOMElement
    {
        foreach ($list->childNodes as $child) {
            if ($child instanceof \DOMElement && 0 === $number--) {
                return $child;
            }
        }

        return null;
    }

    private static function child(\DOMElement $of, string $name): ?\DOMElement
    {
        foreach ($of->childNodes as $child) {
            if ($child instanceof \DOMElement && $name === $child->localName) {
                return $child;
            }
        }

        return null;
    }
}
