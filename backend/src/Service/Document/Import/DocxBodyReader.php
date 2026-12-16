<?php

declare(strict_types=1);

namespace App\Service\Document\Import;

use App\Service\Document\Model\WordBlock;

/**
 * The text of a Word file as blocks, straight from its XML. The file is written
 * again from these blocks, so all of its text has to be here; PhpWord's reader
 * loses fields, content controls and line breaks, and brings deleted text back.
 *
 * One reader reads one file: a field can span paragraphs, so its state stays.
 * Elements are matched by local name, as in {@see \App\Service\File\Office\PptxTextReader}.
 */
final class DocxBodyReader
{
    /** No real text part is this large; a bigger one is not read. */
    private const MAX_PART_BYTES = 32 * 1024 * 1024;

    /** Word has no table with more columns. */
    private const MAX_COLUMNS = 63;

    /** Word's own style ids, for a file without a styles part. */
    private const DEFAULT_HEADINGS = ['Title' => 1, 'Heading1' => 1, 'Heading2' => 2, 'Heading3' => 3, 'Heading4' => 4, 'Heading5' => 5, 'Heading6' => 6];

    /** Text that tracked changes took out, and parts that are no text of the document. */
    private const SKIPPED = ['del', 'moveFrom', 'instrText', 'delText', 'delInstrText', 'pPr', 'rPr', 'sdtPr', 'sdtEndPr', 'tblPr', 'tblPrEx', 'tblGrid', 'trPr', 'tcPr', 'rt', 'footnoteRef', 'Fallback'];

    /** @var array<string, int> heading level by style id */
    private array $headings = [];

    /** @var list<array{code: string, state: 'code'|'text'|'contents'}> the open fields, the innermost last */
    private array $fields = [];

    /** @var list<WordBlock> */
    private array $blocks = [];

    /** Set when a table of contents has no end: its lines are then read as text. */
    private bool $contentsAsText = false;

    /**
     * @return list<WordBlock>
     *
     * @throws \RuntimeException when the file is not a readable Word document
     */
    public function read(string $absolutePath): array
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($absolutePath, \ZipArchive::RDONLY)) {
            throw new \RuntimeException('Document is not a readable zip archive');
        }
        try {
            $main = $this->mainPart($zip);
            $document = $this->part($zip, $main);
            $styles = $this->part($zip, \dirname($main).'/styles.xml');
        } finally {
            $zip->close();
        }
        $body = null === $document ? null : $this->child($document->documentElement, 'body');
        if (null === $body) {
            throw new \RuntimeException('Document has no readable body');
        }
        $this->headings = null === $styles ? self::DEFAULT_HEADINGS : $this->headingStyles($styles);
        $this->contentsAsText = false;
        $this->readBody($body);
        if (\in_array('contents', array_column($this->fields, 'state'), true)) {
            // A damaged table of contents would hide the rest of the file.
            $this->contentsAsText = true;
            $this->readBody($body);
        }

        return $this->blocks;
    }

    private function readBody(\DOMElement $body): void
    {
        $this->fields = [];
        $this->blocks = [];
        $this->readBlocks($body);
    }

    private function readBlocks(\DOMElement $container): void
    {
        foreach ($this->children($container) as $element) {
            match (true) {
                'p' === $element->localName => $this->readParagraph($element),
                'tbl' === $element->localName => $this->readTable($element),
                \in_array($element->localName, self::SKIPPED, true) => null,
                default => $this->readBlocks($element),
            };
        }
    }

    private function readParagraph(\DOMElement $paragraph): void
    {
        $level = $this->headings[$this->value($this->child($this->child($paragraph, 'pPr'), 'pStyle'))] ?? null;
        $boxes = [];
        $parts = explode("\f", $this->paragraphText($paragraph, $boxes));
        foreach ($parts as $i => $text) {
            if ($i > 0) {
                $this->add(WordBlock::TYPE_PAGE_BREAK);
            }
            $text = trim($text, "\n");
            if (null !== $level && '' !== trim($text)) {
                $this->add(WordBlock::TYPE_HEADING, ['text' => trim(str_replace("\n", ' ', $text)), 'level' => $level]);
            } elseif ('' !== $text || (1 === \count($parts) && $this->isBlankLine($paragraph))) {
                $this->add(WordBlock::TYPE_PARAGRAPH, ['text' => $text]);
            }
        }
        foreach ($boxes as $box) {
            $this->readBlocks($box);
        }
    }

    /** An empty paragraph someone typed. One that held a field, a picture or a box is none. */
    private function isBlankLine(\DOMElement $paragraph): bool
    {
        return [] === $this->fields && null !== $this->child($paragraph, 'r')
            && !preg_match('/fldChar|fldSimple|drawing|pict|object|footnoteReference|endnoteReference|sdt/', implode(' ', array_map(
                static fn (\DOMNode $node): string => (string) $node->localName,
                iterator_to_array($paragraph->getElementsByTagName('*'), false),
            )));
    }

    /**
     * One list of cell texts per row. A cell that spans columns is followed by
     * empty ones, so the cells after it stay in their column.
     */
    private function readTable(\DOMElement $table): void
    {
        $rows = $this->rows($table);
        if ([] !== $rows) {
            $this->add(WordBlock::TYPE_TABLE, ['rows' => $rows]);
        }
    }

    /**
     * @return list<list<string>>
     */
    private function rows(\DOMElement $container): array
    {
        $rows = [];
        foreach ($this->children($container) as $element) {
            if ('tr' !== $element->localName) {
                $rows = \in_array($element->localName, self::SKIPPED, true) ? $rows : [...$rows, ...$this->rows($element)];
                continue;
            }
            $properties = $this->child($element, 'trPr');
            if (null !== $this->child($properties, 'del')) {
                continue;
            }
            $cells = [
                ...array_fill(0, min(self::MAX_COLUMNS, (int) $this->value($this->child($properties, 'gridBefore'))), ''),
                ...$this->cells($element),
            ];
            if ([] !== $cells) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function cells(\DOMElement $container): array
    {
        $cells = [];
        foreach ($this->children($container) as $element) {
            if ('tc' === $element->localName) {
                $cells[] = implode("\n", $this->lines($element));
                $span = min(self::MAX_COLUMNS, (int) $this->value($this->child($this->child($element, 'tcPr'), 'gridSpan')));
                array_push($cells, ...array_fill(0, max(0, $span - 1), ''));
            } elseif (!\in_array($element->localName, self::SKIPPED, true)) {
                array_push($cells, ...$this->cells($element));
            }
        }

        return $cells;
    }

    /**
     * What a cell says, line by line. A table inside it becomes text.
     *
     * @return list<string>
     */
    private function lines(\DOMElement $container): array
    {
        $lines = [];
        foreach ($this->children($container) as $element) {
            if ('tbl' === $element->localName) {
                array_push($lines, ...array_map(static fn (array $cells): string => implode(', ', $cells), $this->rows($element)));
            } elseif ('p' === $element->localName) {
                $boxes = [];
                $lines[] = trim(str_replace("\f", "\n", $this->paragraphText($element, $boxes)));
                foreach ($boxes as $box) {
                    array_push($lines, ...$this->lines($box));
                }
            } elseif (!\in_array($element->localName, self::SKIPPED, true)) {
                array_push($lines, ...$this->lines($element));
            }
        }

        return array_values(array_filter($lines, static fn (string $line): bool => '' !== $line));
    }

    /**
     * A field whose code runs past its paragraph has lost its marks, so it
     * hides nothing after it.
     *
     * @param list<\DOMElement> $boxes
     */
    private function paragraphText(\DOMElement $paragraph, array &$boxes): string
    {
        $text = $this->text($paragraph, $boxes);
        $this->fields = array_values(array_filter($this->fields, static fn (array $field): bool => 'code' !== $field['state']));

        return $text;
    }

    /**
     * The text of a paragraph: "\n" for a line break, "\f" for a page break.
     *
     * @param list<\DOMElement> $boxes text boxes anchored in the paragraph, they are paragraphs of their own
     */
    private function text(\DOMElement $container, array &$boxes): string
    {
        $text = '';
        foreach ($this->children($container) as $element) {
            $name = $element->localName;
            if ('fldChar' === $name) {
                $this->field($element);
            } elseif ('instrText' === $name && [] !== $this->fields) {
                $this->fields[array_key_last($this->fields)]['code'] .= $element->textContent;
            } elseif ('txbxContent' === $name) {
                $boxes[] = $element;
            } elseif (\in_array($name, self::SKIPPED, true) || ('r' === $name && $this->isHidden($element))) {
                continue;
            } elseif (!$this->isShown()) {
                $this->text($element, $boxes);
            } else {
                $text .= match ($name) {
                    't' => $element->textContent,
                    'tab', 'ptab' => "\t",
                    'cr' => "\n",
                    'br' => 'page' === $this->attribute($element, 'type') ? "\f" : "\n",
                    'noBreakHyphen' => '-',
                    default => $this->text($element, $boxes),
                };
            }
        }

        return $text;
    }

    /** A field is a code and the text Word shows for it. Only the text is part of the document. */
    private function field(\DOMElement $mark): void
    {
        $type = $this->attribute($mark, 'fldCharType');
        $last = array_key_last($this->fields);
        if ('begin' === $type) {
            $this->fields[] = ['code' => '', 'state' => 'code'];
        } elseif ('separate' === $type && null !== $last) {
            // Word builds a table of contents from the headings, its lines are no text.
            $isContents = !$this->contentsAsText && 1 === preg_match('/^\s*TOC\b/', $this->fields[$last]['code']);
            $this->fields[$last]['state'] = $isContents ? 'contents' : 'text';
            if ($isContents) {
                $this->add(WordBlock::TYPE_TOC);
            }
        } elseif ('end' === $type) {
            array_pop($this->fields);
        }
    }

    private function isShown(): bool
    {
        return [] === array_diff(array_column($this->fields, 'state'), ['text']);
    }

    private function isHidden(\DOMElement $run): bool
    {
        $vanish = $this->child($this->child($run, 'rPr'), 'vanish');

        return null !== $vanish && !\in_array($this->value($vanish), ['0', 'false', 'off'], true);
    }

    /**
     * Word names its heading styles "heading 1" to "heading 9" in every
     * language, only the id is translated. A style of one's own counts by the
     * level it has, or the one it is based on.
     *
     * @return array<string, int>
     */
    private function headingStyles(\DOMDocument $styles): array
    {
        $levels = [];
        $parents = [];
        foreach ($this->children($styles->documentElement, 'style') as $style) {
            $id = $this->attribute($style, 'styleId');
            $name = strtolower($this->value($this->child($style, 'name')));
            $outline = $this->child($this->child($style, 'pPr'), 'outlineLvl');
            if (1 === preg_match('/^heading ([1-9])$/', $name, $match)) {
                $levels[$id] = min(6, (int) $match[1]);
            } elseif ('title' === $name) {
                $levels[$id] = 1;
            } elseif (null !== $outline) {
                // 9 is body text.
                $levels[$id] = (int) $this->value($outline) < 9 ? min(6, (int) $this->value($outline) + 1) : 0;
            }
            $parents[$id] = $this->value($this->child($style, 'basedOn'));
        }
        foreach (array_keys($parents) as $id) {
            $from = $id;
            for ($depth = 0; $depth < 10 && !isset($levels[$from]) && isset($parents[$from]); ++$depth) {
                $from = $parents[$from];
            }
            $levels[$id] ??= $levels[$from] ?? 0;
        }

        return array_filter($levels);
    }

    private function mainPart(\ZipArchive $zip): string
    {
        $relations = $this->part($zip, '_rels/.rels');
        if (null !== $relations) {
            foreach ($this->children($relations->documentElement, 'Relationship') as $relation) {
                if (str_ends_with($relation->getAttribute('Type'), '/officeDocument')) {
                    return ltrim($relation->getAttribute('Target'), '/');
                }
            }
        }

        return 'word/document.xml';
    }

    private function part(\ZipArchive $zip, string $path): ?\DOMDocument
    {
        $stat = $zip->statName($path);
        if (false === $stat || $stat['size'] > self::MAX_PART_BYTES) {
            return null;
        }
        $xml = $zip->getFromName($path);
        // Office never writes a document type; one in the file is an attack on the parser.
        if (false === $xml || '' === $xml || false !== stripos($xml, '<!DOCTYPE')) {
            return null;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($xml, \LIBXML_NONET | \LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $loaded && null !== $document->documentElement ? $document : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function add(string $type, array $payload = []): void
    {
        $this->blocks[] = new WordBlock(uniqid($type[0].'_', true), $type, $payload);
    }

    private function value(?\DOMElement $element): string
    {
        return null === $element ? '' : $this->attribute($element, 'val');
    }

    private function attribute(\DOMElement $element, string $localName): string
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->localName === $localName) {
                return (string) $attribute->nodeValue;
            }
        }

        return '';
    }

    private function child(?\DOMElement $parent, string $localName): ?\DOMElement
    {
        if (null !== $parent) {
            foreach ($this->children($parent, $localName) as $child) {
                return $child;
            }
        }

        return null;
    }

    /**
     * @return \Generator<int, \DOMElement>
     */
    private function children(?\DOMElement $parent, ?string $localName = null): \Generator
    {
        foreach ($parent->childNodes ?? [] as $node) {
            if ($node instanceof \DOMElement && (null === $localName || $node->localName === $localName)) {
                yield $node;
            }
        }
    }
}
