<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

/**
 * One paragraph of a Word file or a slide. Its text lies in pieces, a new one
 * wherever the formatting changes. A change goes into the piece it belongs to,
 * so the formatting stays.
 */
final readonly class Paragraph
{
    /** Stands for a tab, a line break or a page number while searching; no search goes across it. */
    private const GAP = "\u{FFFC}";

    /** Text that tracked changes took out, settings, and the copy for old programs. */
    private const SKIPPED = ['del', 'moveFrom', 'instrText', 'delText', 'delInstrText', 'pPr', 'rPr', 'endParaRPr', 'sdtPr', 'sdtEndPr', 'rt', 'Fallback'];
    private const GAPS = ['tab' => "\t", 'ptab' => "\t", 'br' => "\n", 'cr' => "\n", 'noBreakHyphen' => '-'];

    /** Marks of something that begins or ends elsewhere. */
    private const MARKS = ['bookmarkStart', 'bookmarkEnd', 'commentRangeStart', 'commentRangeEnd', 'permStart', 'permEnd'];
    private const PICTURES = ['drawing', 'pict', 'object'];

    /** Between two tables, or behind one at the end of a cell, Word needs a paragraph. */
    private const BLOCKS = ['tbl', 'sdt'];

    public function __construct(
        public \DOMElement $element,
        private ?FixedFields $fixed = null,
    ) {
    }

    /** Another paragraph of the same part of the file. */
    public function at(\DOMElement $element): self
    {
        return new self($element, $this->fixed);
    }

    public function text(): string
    {
        return implode('', array_column($this->pieces(), 1));
    }

    /** @return int how often the text was found and replaced */
    public function replace(string $search, string $with): int
    {
        $pieces = $this->pieces();
        $line = '';
        $starts = [];
        foreach ($pieces as [$node, $text]) {
            $starts[] = \strlen($line);
            $line .= null === $node ? self::GAP : $text;
        }
        $found = preg_match_all(WordChanges::pattern($search), $line, $matches, \PREG_OFFSET_CAPTURE);
        // From the end, so that the places further left stay where they are.
        foreach (array_reverse($matches[0] ?? []) as [$matched, $at]) {
            foreach (array_reverse(WordChanges::between($matched, $with)) as [$from, $length, $text]) {
                self::put($pieces, $starts, $at + $from, $length, $text);
            }
        }

        return (int) $found;
    }

    /**
     * Makes this the whole text. Words that stay keep their formatting.
     *
     * @return bool false when that would move a tab, a line break or a page number; nothing is changed then
     */
    public function write(string $text): bool
    {
        $pieces = $this->pieces();
        $starts = [];
        $line = '';
        foreach ($pieces as [, $part]) {
            $starts[] = \strlen($line);
            $line .= $part;
        }
        $changes = WordChanges::between($line, $text);
        foreach ($changes as [$at, $length, $new]) {
            $touched = array_filter($pieces, static fn (array $piece, int $index): bool => null === $piece[0]
                && $at < $starts[$index] + \strlen($piece[1]) && $at + $length > $starts[$index], \ARRAY_FILTER_USE_BOTH);
            if ([] !== $touched || null === self::pieceFor($pieces, $starts, $at, $length) || 1 === preg_match('/[\n\r\t]/', $new)) {
                return false;
            }
        }
        foreach (array_reverse($changes) as [$at, $length, $new]) {
            self::put($pieces, $starts, $at, $length, $new);
        }

        return true;
    }

    /** A new paragraph with the look of this one; it is not in the document yet. */
    public function another(string $text, \DOMDocument $in): self
    {
        $space = (string) $this->element->namespaceURI;
        $prefix = '' === (string) $this->element->prefix ? '' : $this->element->prefix.':';
        $new = $in->createElementNS($space, $prefix.'p');
        $settings = self::child($this->element, 'pPr');
        if (null !== $settings) {
            $copy = $in->importNode($settings, true);
            \assert($copy instanceof \DOMElement);
            // A section ends with the paragraph it stands in, not with a second one.
            foreach (['sectPr', 'pPrChange'] as $name) {
                self::child($copy, $name)?->remove();
            }
            $new->appendChild($copy);
        }
        $run = $in->createElementNS($space, $prefix.'r');
        $look = self::child($this->firstRun(), 'rPr');
        if (null !== $look) {
            $copy = $in->importNode($look, true);
            \assert($copy instanceof \DOMElement);
            foreach (['hlinkClick', 'hlinkMouseOver', 'rPrChange'] as $name) {
                self::child($copy, $name)?->remove();
            }
            $run->appendChild($copy);
        }
        $piece = $in->createElementNS($space, $prefix.'t');
        $run->appendChild($piece);
        $new->appendChild($run);
        self::set($piece, $text);

        return new self($new);
    }

    /**
     * Takes the paragraph out. Where the file needs one, or a picture hangs on
     * it, only its text goes.
     *
     * @return bool false when it holds one end of a field, such as a table of contents
     */
    public function remove(): bool
    {
        $fields = ['begin' => 0, 'end' => 0];
        $keep = null !== self::child(self::child($this->element, 'pPr'), 'sectPr');
        foreach ($this->element->getElementsByTagName('*') as $inside) {
            if ('fldChar' === $inside->localName) {
                foreach ($inside->attributes as $attribute) {
                    if (isset($fields[$attribute->value])) {
                        ++$fields[$attribute->value];
                    }
                }
            }
            $keep = $keep || \in_array($inside->localName, self::PICTURES, true);
        }
        if ($fields['begin'] !== $fields['end']) {
            return false;
        }
        if ($keep || $this->isNeeded()) {
            foreach ($this->pieces() as [$node]) {
                if (null !== $node) {
                    self::set($node, '');
                }
            }

            return true;
        }
        foreach (iterator_to_array($this->element->childNodes, false) as $child) {
            if (\in_array($child->localName, self::MARKS, true)) {
                $this->element->parentNode?->insertBefore($child, $this->element);
            }
        }
        $this->element->parentNode?->removeChild($this->element);

        return true;
    }

    /** The nearest element around the paragraph with that name. */
    public function within(string $localName): ?\DOMElement
    {
        for ($node = $this->element->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
            if ($localName === $node->localName) {
                return $node;
            }
        }

        return null;
    }

    /** What the file calls the look of the paragraph: a style of Word, or the part a shape plays on a slide. */
    public function look(): string
    {
        $style = self::child(self::child($this->element, 'pPr'), 'pStyle');
        $shape = null === $style ? $this->within('sp') : null;
        foreach ($shape?->getElementsByTagName('*') ?? [] as $inside) {
            if ('ph' === $inside->localName) {
                return $inside->getAttribute('type');
            }
        }

        return null === $style ? '' : self::value($style);
    }

    /**
     * A cell and a shape have at least one paragraph, and a cell ends with one.
     * Word takes two tables with nothing between them for one.
     */
    private function isNeeded(): bool
    {
        [$before, $after] = [$this->neighbour(false), $this->neighbour(true)];
        if ('p' === $before || 'p' === $after) {
            return false;
        }

        return \in_array($before, self::BLOCKS, true) || !\in_array($after, self::BLOCKS, true);
    }

    /** What stands next to the paragraph, or '' at the end of its cell, shape or document. */
    private function neighbour(bool $isAfter): string
    {
        $node = $this->element;
        do {
            $node = $isAfter ? $node->nextSibling : $node->previousSibling;
        } while (null !== $node && (!$node instanceof \DOMElement || \in_array($node->localName, self::MARKS, true)));

        return \in_array($node?->localName, ['p', ...self::BLOCKS], true) ? (string) $node->localName : '';
    }

    private function firstRun(): ?\DOMElement
    {
        foreach ($this->pieces() as [$node]) {
            $run = $node?->parentNode;
            if ($run instanceof \DOMElement && 'hyperlink' !== $run->parentNode?->localName) {
                return $run;
            }
        }

        return null;
    }

    /** @return list<array{0: \DOMElement|null, 1: string}> the element that holds the text, or null for a gap */
    private function pieces(): array
    {
        $pieces = [];
        $this->collect($this->element, $pieces);

        return $pieces;
    }

    /** @param list<array{0: \DOMElement|null, 1: string}> $pieces */
    private function collect(\DOMElement $in, array &$pieces): void
    {
        foreach ($in->childNodes as $node) {
            $name = (string) $node->localName;
            // A paragraph inside this one stands in a text box and is one of its own.
            if (!$node instanceof \DOMElement || 'p' === $name || \in_array($name, self::SKIPPED, true)) {
                continue;
            }
            if ('t' === $name) {
                $pieces[] = [true === $this->fixed?->holds($node) ? null : $node, $node->textContent];
            } elseif (FixedFields::isOne($node)) {
                $pieces[] = [null, trim($node->textContent)];
            } elseif (isset(self::GAPS[$name])) {
                $pieces[] = [null, self::GAPS[$name]];
            } else {
                $this->collect($node, $pieces);
            }
        }
    }

    /**
     * @param list<array{0: \DOMElement|null, 1: string}> $pieces
     * @param list<int>                                   $starts where each piece began before anything was changed
     */
    private static function put(array $pieces, array $starts, int $at, int $length, string $text): void
    {
        $first = self::pieceFor($pieces, $starts, $at, $length);
        foreach ($pieces as $index => [$node, $original]) {
            $from = max(0, $at - $starts[$index]);
            $to = min(\strlen($original), $at + $length - $starts[$index]);
            if (null === $node || ($index !== $first && $to <= $from)) {
                continue;
            }
            $now = $node->textContent;
            self::set($node, substr($now, 0, $from).($index === $first ? $text : '').substr($now, max($from, $to)));
        }
    }

    /**
     * Where the new text goes: into the piece the change begins in. Text that
     * is only added belongs to the words on its left.
     *
     * @param list<array{0: \DOMElement|null, 1: string}> $pieces
     * @param list<int>                                   $starts
     */
    private static function pieceFor(array $pieces, array $starts, int $at, int $length): ?int
    {
        $beginning = null;
        foreach ($pieces as $index => [$node, $text]) {
            $end = $starts[$index] + \strlen($text);
            if (null === $node || $at < $starts[$index] || $at > $end) {
                continue;
            }
            if (0 === $length ? $at > $starts[$index] : $at < $end) {
                return $index;
            }
            $beginning ??= $index;
        }

        return $beginning;
    }

    private static function set(\DOMElement $piece, string $text): void
    {
        // Characters XML has no place for would make the file unreadable.
        $piece->textContent = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
        // Word drops a space at either end without this; a slide does not know it.
        if ($text !== trim($text) && str_contains((string) $piece->namespaceURI, 'wordprocessingml')) {
            $piece->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        }
    }

    private static function child(?\DOMElement $parent, string $localName): ?\DOMElement
    {
        foreach ($parent->childNodes ?? [] as $node) {
            if ($node instanceof \DOMElement && $localName === $node->localName) {
                return $node;
            }
        }

        return null;
    }

    private static function value(\DOMElement $element): string
    {
        foreach ($element->attributes as $attribute) {
            if ('val' === $attribute->localName) {
                return $attribute->value;
            }
        }

        return '';
    }
}
