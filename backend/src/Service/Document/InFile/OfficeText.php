<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

/**
 * The text of a Word or PowerPoint file, open for changes in the file itself.
 * Each paragraph has a number the model names it by. A number stays the same
 * while the file is open; a new paragraph gets the next free one.
 */
final class OfficeText
{
    public const AFTER = 'after';
    public const BEFORE = 'before';
    public const AFTER_TABLE = 'after_table';
    public const PLACES = [self::AFTER, self::BEFORE, self::AFTER_TABLE];

    /** @var array<int, Paragraph> by number */
    private array $paragraphs = [];

    private function __construct(
        private readonly OfficePackage $package,
    ) {
        foreach ($package->parts() as $part) {
            $fixed = FixedFields::in($part['document']);
            foreach ($part['document']->getElementsByTagName('*') as $element) {
                $paragraph = 'p' === $element->localName ? new Paragraph($element, $fixed) : null;
                // Word keeps a copy of each text box for old programs, and what tracked changes took out.
                if (null !== $paragraph && null === $paragraph->within('Fallback') && !$paragraph->isTakenOut()) {
                    $this->paragraphs[\count($this->paragraphs) + 1] = $paragraph;
                }
            }
        }
    }

    public static function open(string $absolutePath): ?self
    {
        $package = OfficePackage::open($absolutePath);

        return null === $package ? null : new self($package);
    }

    public function format(): string
    {
        return $this->package->format();
    }

    /**
     * The paragraphs with text, in the order they are read, and the cells and
     * titles that wait for one.
     *
     * @return list<array{number: int, area: string, look: string, row: int, text: string}> row: the same for the cells of one table row, 0 outside a table
     */
    public function lines(): array
    {
        $numbers = [];
        foreach ($this->paragraphs as $number => $paragraph) {
            $numbers[spl_object_id($paragraph->element)] = $number;
        }
        $lines = [];
        $row = null;
        $rows = 0;
        foreach ($this->package->parts() as $part) {
            foreach ($part['document']->getElementsByTagName('*') as $element) {
                $number = 'p' === $element->localName ? $numbers[spl_object_id($element)] ?? null : null;
                $text = null === $number ? '' : $this->paragraphs[$number]->text();
                if (null === $number || ('' === trim($text) && !$this->paragraphs[$number]->isEmptyPlace())) {
                    continue;
                }
                $around = $this->paragraphs[$number]->within('tr');
                $rows += null !== $around && $around !== $row ? 1 : 0;
                $row = $around;
                $lines[] = [
                    'number' => $number,
                    'area' => $part['area'],
                    'look' => $this->paragraphs[$number]->look(),
                    'row' => null === $row ? 0 : $rows,
                    'text' => $text,
                ];
            }
        }

        return $lines;
    }

    /** The text alone, for the search of the library. */
    public function plain(): string
    {
        $plain = [];
        $area = null;
        foreach ($this->lines() as $line) {
            if ('' === trim($line['text'])) {
                continue;
            }
            if ($area !== $line['area'] && str_starts_with($line['area'], 'Slide')) {
                $plain[] = '## '.$line['area'];
            }
            $area = $line['area'];
            $plain[] = $line['text'];
        }

        return implode("\n", $plain);
    }

    public function has(int $number): bool
    {
        return isset($this->paragraphs[$number]);
    }

    public function text(int $number): string
    {
        return $this->paragraphs[$number]->text();
    }

    /** @return list<int> the empty cells in the table row the paragraph stands in */
    public function emptyBeside(int $number): array
    {
        $row = array_column($this->lines(), 'row', 'number')[$number] ?? 0;

        return 0 === $row ? [] : array_column(array_filter($this->lines(), static fn (array $line): bool => $row === $line['row'] && '' === trim($line['text'])), 'number');
    }

    /** @return array<int, int> number of each paragraph with the text => how often it was found there */
    public function replace(string $search, string $with): array
    {
        $found = [];
        foreach ($this->paragraphs as $number => $paragraph) {
            $twin = $this->twin($paragraph);
            $here = $paragraph->replace($search, $with);
            if ($here > 0) {
                $twin?->replace($search, $with);
                $this->package->touch($paragraph->element);
                $found[$number] = $here;
            }
        }

        return $found;
    }

    /** @return bool false when the new text would move a tab, a line break or a page number */
    public function write(int $number, string $text): bool
    {
        $twin = $this->twin($this->paragraphs[$number]);
        if (!$this->paragraphs[$number]->write($text)) {
            return false;
        }
        $twin?->write($text);
        $this->package->touch($this->paragraphs[$number]->element);

        return true;
    }

    /**
     * @param list<string> $texts
     * @param int          $like  the paragraph whose look the new ones take
     *
     * @return list<int>|null the numbers of the new paragraphs, null when the paragraph stands in no table but was said to
     */
    public function add(int $number, string $place, array $texts, int $like): ?array
    {
        $paragraph = $this->paragraphs[$number];
        $twin = $this->twin($paragraph);
        $new = self::insert($paragraph, $place, $texts, $this->paragraphs[$like]);
        if (null === $new) {
            return null;
        }
        if (null !== $twin) {
            self::insert($twin, $place, $texts, $this->twin($this->paragraphs[$like]) ?? $this->paragraphs[$like]);
        }
        $added = [];
        foreach ($new as $one) {
            $this->paragraphs[] = $one;
            $added[] = (int) array_key_last($this->paragraphs);
        }
        $this->package->touch($paragraph->element);

        return $added;
    }

    /** @return bool false when the paragraph is one end of a field and has to stay */
    public function remove(int $number): bool
    {
        $paragraph = $this->paragraphs[$number];
        $twin = $this->twin($paragraph);
        if (!$paragraph->remove()) {
            return false;
        }
        $twin?->remove();
        $this->package->touch($paragraph->element);
        if (null === $paragraph->element->parentNode) {
            unset($this->paragraphs[$number]);
        }

        return true;
    }

    /** @throws \RuntimeException when the copy cannot be written */
    public function saveAs(string $absolutePath): void
    {
        $this->package->saveAs($absolutePath);
    }

    /**
     * @param list<string> $texts
     *
     * @return list<Paragraph>|null null when there is no table to go below
     */
    private static function insert(Paragraph $at, string $place, array $texts, Paragraph $like): ?array
    {
        $anchor = self::AFTER_TABLE === $place ? self::outermostTable($at) : $at->element;
        if (null === $anchor) {
            return null;
        }
        $document = $anchor->ownerDocument;
        $parent = $anchor->parentNode;
        \assert($document instanceof \DOMDocument && $parent instanceof \DOMNode);
        $next = self::BEFORE === $place ? $anchor : $anchor->nextSibling;
        $new = [];
        foreach ($texts as $text) {
            $new[] = $one = $like->another($text, $document);
            $parent->insertBefore($one->element, $next);
        }

        return $new;
    }

    private static function outermostTable(Paragraph $paragraph): ?\DOMElement
    {
        $table = $paragraph->within('tbl');
        while (null !== $table && null !== ($around = new Paragraph($table)->within('tbl'))) {
            $table = $around;
        }

        return $table;
    }

    /**
     * Word writes a text box twice: for itself, and as a copy for old
     * programs. Both have to say the same.
     */
    private function twin(Paragraph $paragraph): ?Paragraph
    {
        $choice = $paragraph->within('Choice');
        $copy = null;
        foreach ($choice?->parentNode->childNodes ?? [] as $node) {
            if ($node instanceof \DOMElement && 'Fallback' === $node->localName) {
                $copy = $node;
            }
        }
        if (null === $choice || null === $copy) {
            return null;
        }
        $own = self::paragraphsIn($choice);
        $copied = self::paragraphsIn($copy);
        $index = array_search($paragraph->element, $own, true);

        return false !== $index && \count($own) === \count($copied) ? $paragraph->at($copied[$index]) : null;
    }

    /** @return list<\DOMElement> */
    private static function paragraphsIn(\DOMElement $element): array
    {
        return array_values(array_filter(iterator_to_array($element->getElementsByTagName('*'), false), static fn (\DOMElement $inside): bool => 'p' === $inside->localName));
    }
}
