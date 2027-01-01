<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

/**
 * An .xlsx as the ZIP of XML it is. A part is opened when somebody asks for
 * it, and only changed ones are written back.
 */
final class WorkbookPackage
{
    /** A sheet is some ten times as big in memory as it is in the file. */
    private const MAX_PART_BYTES = 16 * 1024 * 1024;
    private const TYPES = '[Content_Types].xml';
    private const WORKBOOK = 'spreadsheetml.sheet.main+xml';
    private const SHEET = 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml';
    private const RELATION = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** What may stand before the settings for calculating, in this order. */
    private const BEFORE_CALCULATION = ['fileVersion', 'fileSharing', 'workbookPr', 'workbookProtection', 'bookViews', 'sheets', 'functionGroups', 'externalReferences', 'definedNames'];

    /** @var array<string, \DOMDocument> */
    private array $open = [];

    /** @var array<string, true> */
    private array $changed = [];

    /** @var list<string> */
    private array $dropped = [];

    private function __construct(
        private readonly string $path,
        private readonly string $workbook,
    ) {
    }

    /** Null for any other file, also for one with macros. */
    public static function open(string $absolutePath): ?self
    {
        $package = is_file($absolutePath) ? new self($absolutePath, '') : null;
        $workbook = $package?->related('', 'officeDocument')[0] ?? null;
        foreach (null === $workbook ? [] : $package->find(self::TYPES)?->getElementsByTagName('*') ?? [] as $entry) {
            $isIt = '/'.$workbook === $entry->getAttribute('PartName') || 'xml' === strtolower($entry->getAttribute('Extension'));
            if ($isIt && str_ends_with($entry->getAttribute('ContentType'), self::WORKBOOK)) {
                return new self($absolutePath, $workbook);
            }
        }

        return null;
    }

    /** @return string the name of the part that holds the sheet */
    public function sheet(string $name): string
    {
        return $this->sheets()[$name] ?? throw new NotInFileException('The sheet is not in the file');
    }

    /** @return array<string, string> the part of each sheet by its name, in order; a page that is only a chart is not one */
    public function sheets(): array
    {
        $sheets = [];
        $relations = $this->relations($this->workbook);
        foreach ($this->elements($this->workbook, 'sheet') as $sheet) {
            foreach ($sheet->attributes as $attribute) {
                $relation = '' !== (string) $attribute->prefix && 'id' === $attribute->localName ? $relations[$attribute->value] ?? null : null;
                if ('worksheet' === ($relation['type'] ?? null)) {
                    $sheets[$sheet->getAttribute('name')] = $relation['part'];
                }
            }
        }

        return $sheets;
    }

    /** An empty sheet behind the others. */
    public function addSheet(string $name): void
    {
        $last = $this->elements($this->workbook, 'sheet');
        $last = end($last) ?: throw new NotInFileException('The file has no sheets');
        $ids = array_map(static fn (\DOMElement $sheet): int => (int) $sheet->getAttribute('sheetId'), $this->elements($this->workbook, 'sheet'));
        $taken = array_map(static fn (\DOMElement $entry): string => strtolower($entry->getAttribute('PartName')), $this->elements(self::TYPES, 'Override'));
        $number = 1;
        $part = '';
        do {
            $part = \dirname($this->workbook).'/worksheets/sheet'.$number++.'.xml';
        } while (\in_array(strtolower('/'.$part), $taken, true));

        $list = $this->part(self::relationsOf($this->workbook))->documentElement;
        $types = $this->part(self::TYPES)->documentElement;
        \assert($list instanceof \DOMElement && $types instanceof \DOMElement);
        $relation = self::element($list, 'Relationship');
        $relation->setAttribute('Id', 'rIdSheet'.$number);
        $relation->setAttribute('Type', self::RELATION.'/worksheet');
        $relation->setAttribute('Target', '/'.$part);
        $list->appendChild($relation);
        $entry = self::element($types, 'Override');
        $entry->setAttribute('PartName', '/'.$part);
        $entry->setAttribute('ContentType', self::SHEET);
        $types->appendChild($entry);
        $sheet = self::element($last, 'sheet');
        $sheet->setAttribute('name', $name);
        $sheet->setAttribute('sheetId', (string) (max($ids) + 1));
        $sheet->setAttributeNS(self::RELATION, 'r:id', 'rIdSheet'.$number);
        $last->parentNode?->appendChild($sheet);

        $this->open[$part] = new \DOMDocument('1.0', 'UTF-8');
        $this->open[$part]->loadXML('<worksheet xmlns="'.$last->namespaceURI.'"><sheetData/></worksheet>');
        array_map($this->touch(...), [self::TYPES, self::relationsOf($this->workbook), $this->workbook, $part]);
    }

    /** @return string the part that holds the sheets and the names of the file */
    public function workbook(): string
    {
        return $this->workbook;
    }

    public function styles(): string
    {
        return $this->related($this->workbook, 'styles')[0] ?? throw new NotInFileException('The file has no styles');
    }

    /** @return list<string> the parts of that type the part points to */
    public function related(string $part, string $type): array
    {
        return array_values(array_column(array_filter($this->relations($part), static fn (array $relation): bool => $type === $relation['type']), 'part'));
    }

    public function part(string $name): \DOMDocument
    {
        return $this->find($name) ?? throw new NotInFileException('A part of the file cannot be read: '.$name);
    }

    /** @return list<\DOMElement> */
    public function elements(string $part, string $name): array
    {
        return array_values(array_filter(iterator_to_array($this->part($part)->getElementsByTagName('*'), false), static fn (\DOMElement $element): bool => $name === $element->localName));
    }

    public function touch(string $part): void
    {
        $this->changed[$part] = true;
    }

    public function isFrom1904(): bool
    {
        return array_any($this->elements($this->workbook, 'workbookPr'), static fn (\DOMElement $about): bool => \in_array($about->getAttribute('date1904'), ['1', 'true'], true));
    }

    /**
     * Whatever opens the file calculates it once. The list of the cells to
     * calculate goes: it may name one that has no formula any more, and then
     * Excel takes the file for damaged. It writes a new one by itself.
     */
    public function calculateOnLoad(): void
    {
        $root = $this->part($this->workbook)->documentElement;
        \assert($root instanceof \DOMElement);
        $calculation = $after = null;
        foreach ($root->childNodes as $child) {
            if ('calcPr' === $child->localName) {
                $calculation = $child;
            } elseif (\in_array($child->localName, self::BEFORE_CALCULATION, true)) {
                $after = $child;
            }
        }
        if (!$calculation instanceof \DOMElement) {
            $calculation = self::element($root, 'calcPr');
            $root->insertBefore($calculation, $after?->nextSibling);
        }
        $calculation->setAttribute('fullCalcOnLoad', '1');
        $this->touch($this->workbook);
        $this->dropCalculationOrder();
    }

    /** @throws \RuntimeException when the file cannot be written */
    public function saveAs(string $absolutePath): void
    {
        $zip = new \ZipArchive();
        if (($absolutePath !== $this->path && !copy($this->path, $absolutePath)) || true !== $zip->open($absolutePath)) {
            throw new \RuntimeException('The copy of the workbook could not be written');
        }
        $isWritten = true;
        foreach (array_keys($this->changed) as $name) {
            $isWritten = $zip->addFromString($name, (string) $this->part($name)->saveXML()) && $isWritten;
        }
        foreach ($this->dropped as $name) {
            $zip->deleteName($name);
        }
        if (!$zip->close() || !$isWritten) {
            throw new \RuntimeException('The changes of the workbook could not be written');
        }
    }

    /** An element as the one beside or around it is written, with its prefix. */
    public static function element(\DOMElement $like, string $name): \DOMElement
    {
        $element = $like->ownerDocument?->createElementNS((string) $like->namespaceURI, ('' === (string) $like->prefix ? '' : $like->prefix.':').$name);

        return $element instanceof \DOMElement ? $element : throw new NotInFileException('The XML of the file cannot be changed');
    }

    private function dropCalculationOrder(): void
    {
        $part = $this->related($this->workbook, 'calcChain')[0] ?? null;
        if (null === $part) {
            return;
        }
        foreach ([self::TYPES, self::relationsOf($this->workbook)] as $list) {
            foreach (iterator_to_array($this->part($list)->getElementsByTagName('*'), false) as $entry) {
                if ('/'.$part === $entry->getAttribute('PartName') || str_ends_with($entry->getAttribute('Type'), '/calcChain')) {
                    $entry->parentNode?->removeChild($entry);
                    $this->touch($list);
                }
            }
        }
        $this->dropped[] = $part;
    }

    private function find(string $name): ?\DOMDocument
    {
        if (!isset($this->open[$name])) {
            $zip = new \ZipArchive();
            if (true !== $zip->open($this->path, \ZipArchive::RDONLY)) {
                return null;
            }
            $document = OfficePackage::read($zip, $name, self::MAX_PART_BYTES);
            $zip->close();
            if (null === $document) {
                return null;
            }
            $this->open[$name] = $document;
        }

        return $this->open[$name];
    }

    /** @return array<string, array{type: string, part: string}> by their id; what is outside of the file is left out */
    private function relations(string $part): array
    {
        $relations = [];
        foreach ($this->find(self::relationsOf($part))?->getElementsByTagName('*') ?? [] as $relation) {
            $target = $relation->getAttribute('Target');
            if ('' === $target || 'External' === $relation->getAttribute('TargetMode')) {
                continue;
            }
            $path = [];
            foreach (explode('/', str_starts_with($target, '/') ? $target : \dirname($part).'/'.$target) as $step) {
                match ($step) {
                    '', '.' => null,
                    '..' => array_pop($path),
                    default => $path[] = $step,
                };
            }
            $relations[$relation->getAttribute('Id')] = ['type' => basename($relation->getAttribute('Type')), 'part' => implode('/', $path)];
        }

        return $relations;
    }

    private static function relationsOf(string $part): string
    {
        return ltrim(\dirname($part).'/_rels/'.basename($part).'.rels', './');
    }
}
