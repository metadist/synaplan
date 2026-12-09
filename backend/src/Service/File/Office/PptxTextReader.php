<?php

declare(strict_types=1);

namespace App\Service\File\Office;

/**
 * Reads a .pptx as the zip of XML it is. Every slide comes back in show
 * order with its title, the text of every shape (grouped shapes, tables,
 * SmartArt and chart data included) and the speaker notes. Pictures are
 * counted and never loaded, so a deck full of photos costs no memory.
 *
 * Elements are matched by local name: the strict and the transitional
 * OOXML namespaces then read the same.
 */
final readonly class PptxTextReader
{
    /** No slide, chart or notes part is this large; a bigger one is not read. */
    private const MAX_PART_BYTES = 16 * 1024 * 1024;

    /**
     * A chart keeps all its figures. The limits only stop a plot of
     * thousands of points from burying the rest of the deck, and what they
     * cut is named in the text.
     */
    private const MAX_CHART_SERIES = 50;

    private const MAX_CHART_POINTS = 500;

    /** Placeholders that repeat on every slide and say nothing about it. */
    private const FURNITURE_PLACEHOLDERS = ['sldNum', 'dt', 'ftr', 'hdr', 'sldImg'];

    private const TITLE_PLACEHOLDERS = ['title', 'ctrTitle'];

    /**
     * @return list<DeckSlide>
     *
     * @throws \RuntimeException when the file is not a readable presentation
     */
    public function slides(string $absolutePath): array
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($absolutePath, \ZipArchive::RDONLY)) {
            throw new \RuntimeException('Presentation is not a readable zip archive');
        }

        try {
            $slides = [];
            foreach ($this->slidePaths($zip) as $index => $path) {
                $slides[] = $this->slide($zip, $path, $index + 1);
            }

            return $slides;
        } finally {
            $zip->close();
        }
    }

    /**
     * Slide parts in show order. The order lives in presentation.xml; a deck
     * without a usable list falls back to the numbered file names.
     *
     * @return list<string>
     */
    private function slidePaths(\ZipArchive $zip): array
    {
        $targets = $this->relationships($zip, 'ppt/presentation.xml');
        $presentation = $this->part($zip, 'ppt/presentation.xml');
        $ordered = [];

        if (null !== $presentation) {
            foreach ($this->descendants($presentation->documentElement, 'sldId') as $slideId) {
                $path = $targets[$this->relationshipId($slideId, 'id')]['path'] ?? null;
                if (null !== $path && false !== $zip->locateName($path)) {
                    $ordered[] = $path;
                }
            }
        }
        if ([] !== $ordered) {
            return $ordered;
        }

        $numbered = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            if (1 === preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $match)) {
                $numbered[(int) $match[1]] = $name;
            }
        }
        ksort($numbered);

        return array_values($numbered);
    }

    private function slide(\ZipArchive $zip, string $path, int $number): DeckSlide
    {
        $document = $this->part($zip, $path);
        if (null === $document) {
            return new DeckSlide($number, '', [], '', 0);
        }

        $relations = $this->relationships($zip, $path);
        $state = ['title' => '', 'lines' => []];
        foreach ($this->descendants($document->documentElement, 'spTree') as $tree) {
            $this->readShapes($zip, $tree, $relations, $state);
            break;
        }

        // A picture is a picture wherever it sits: its own shape, the fill of
        // a shape, or the slide background.
        $pictures = iterator_count($this->descendants($document->documentElement, 'blipFill'));

        $title = $state['title'];
        $lines = $state['lines'];
        if ('' === $title && [] !== $lines) {
            $title = array_shift($lines);
        }

        return new DeckSlide($number, $title, $lines, $this->notes($zip, $relations), $pictures);
    }

    /**
     * Walk one shape container in document order, descending into groups.
     *
     * @param array<string, array{path: string, type: string}> $relations
     * @param array{title: string, lines: list<string>}        $state
     */
    private function readShapes(\ZipArchive $zip, \DOMElement $container, array $relations, array &$state): void
    {
        foreach ($this->children($container) as $shape) {
            switch ($shape->localName) {
                case 'sp':
                    $this->readTextShape($shape, $state);
                    break;
                case 'grpSp':
                    $this->readShapes($zip, $shape, $relations, $state);
                    break;
                case 'pic':
                    $this->readAltText($shape, $state);
                    break;
                case 'graphicFrame':
                    $this->readFrame($zip, $shape, $relations, $state);
                    break;
                case 'AlternateContent':
                    // The same content twice, for newer and older readers: take one.
                    $branch = $this->child($shape, 'Choice') ?? $this->child($shape, 'Fallback');
                    if (null !== $branch) {
                        $this->readShapes($zip, $branch, $relations, $state);
                    }
                    break;
            }
        }
    }

    /**
     * @param array{title: string, lines: list<string>} $state
     */
    private function readTextShape(\DOMElement $shape, array &$state): void
    {
        $placeholder = $this->placeholderType($shape);
        if (\in_array($placeholder, self::FURNITURE_PLACEHOLDERS, true)) {
            return;
        }

        $body = $this->child($shape, 'txBody');
        if (null === $body) {
            return;
        }

        $paragraphs = $this->paragraphs($body);
        if ([] === $paragraphs) {
            return;
        }

        if ('' === $state['title'] && \in_array($placeholder, self::TITLE_PLACEHOLDERS, true)) {
            $state['title'] = implode(' ', $paragraphs);

            return;
        }

        array_push($state['lines'], ...$paragraphs);
    }

    /**
     * The description an author (or PowerPoint itself) gave a picture.
     *
     * @param array{title: string, lines: list<string>} $state
     */
    private function readAltText(\DOMElement $picture, array &$state): void
    {
        foreach ($this->descendants($picture, 'cNvPr') as $properties) {
            $description = trim($properties->getAttribute('descr'));
            if ('' !== $description) {
                $state['lines'][] = '[Picture: '.$this->oneLine($description).']';
            }

            return;
        }
    }

    /**
     * A graphic frame holds a table, a chart or a SmartArt diagram.
     *
     * @param array<string, array{path: string, type: string}> $relations
     * @param array{title: string, lines: list<string>}        $state
     */
    private function readFrame(\ZipArchive $zip, \DOMElement $frame, array $relations, array &$state): void
    {
        foreach ($this->descendants($frame, 'tbl') as $table) {
            array_push($state['lines'], ...$this->tableRows($table));

            return;
        }

        foreach ($this->descendants($frame, 'chart') as $chart) {
            $path = $relations[$this->relationshipId($chart, 'id')]['path'] ?? null;
            if (null !== $path) {
                array_push($state['lines'], ...$this->chartLines($zip, $path));
            }

            return;
        }

        foreach ($this->descendants($frame, 'relIds') as $diagram) {
            $path = $relations[$this->relationshipId($diagram, 'dm')]['path'] ?? null;
            $data = null !== $path ? $this->part($zip, $path) : null;
            if (null !== $data) {
                foreach ($this->descendants($data->documentElement, 'pt') as $point) {
                    array_push($state['lines'], ...$this->paragraphs($point));
                }
            }

            return;
        }
    }

    /**
     * @return list<string> one Markdown table row per table row
     */
    private function tableRows(\DOMElement $table): array
    {
        $rows = [];
        foreach ($this->children($table, 'tr') as $row) {
            $cells = [];
            foreach ($this->children($row, 'tc') as $cell) {
                $cells[] = str_replace('|', '\\|', implode(' ', $this->paragraphs($cell)));
            }
            if ('' !== trim(implode('', $cells))) {
                $rows[] = '| '.implode(' | ', $cells).' |';
            }
        }

        return $rows;
    }

    /**
     * The numbers a chart was drawn from. PowerPoint keeps them in the chart
     * part, so they are text even when the slide shows only a picture of them.
     *
     * @return list<string>
     */
    private function chartLines(\ZipArchive $zip, string $path): array
    {
        $chart = $this->part($zip, $path);
        if (null === $chart) {
            return [];
        }

        // The chart's own title only: an axis title further down is not it.
        $plot = null !== $chart->documentElement ? $this->child($chart->documentElement, 'chart') : null;
        $titleNode = null !== $plot ? $this->child($plot, 'title') : null;
        $title = null !== $titleNode ? implode(' ', $this->paragraphs($titleNode)) : '';

        $lines = ['' !== $title ? 'Chart: '.$title : 'Chart'];
        $seriesCount = 0;
        $seriesLeftOut = 0;
        foreach ($this->descendants($chart->documentElement, 'ser') as $series) {
            if (++$seriesCount > self::MAX_CHART_SERIES) {
                ++$seriesLeftOut;
                continue;
            }

            $name = $this->cachedValues($series, 'tx')[0] ?? 'Series '.$seriesCount;
            $categories = $this->cachedValues($series, 'cat');
            $values = $this->cachedValues($series, 'val');
            if ([] === $values) {
                // Scatter and bubble charts name their axes x and y.
                $categories = $this->cachedValues($series, 'xVal');
                $values = $this->cachedValues($series, 'yVal');
            }

            $points = [];
            foreach (\array_slice($values, 0, self::MAX_CHART_POINTS, true) as $index => $value) {
                $label = $categories[$index] ?? (string) ($index + 1);
                $points[] = $label.' = '.$this->number($value);
            }
            $pointsLeftOut = \count($values) - \count($points);
            if ($pointsLeftOut > 0) {
                $points[] = sprintf('(%d more values not shown)', $pointsLeftOut);
            }
            $lines[] = $name.': '.implode('; ', $points);
        }
        if ($seriesLeftOut > 0) {
            $lines[] = sprintf('(%d more series not shown)', $seriesLeftOut);
        }

        return $seriesCount > 0 || '' !== $title ? $lines : [];
    }

    /**
     * The values a chart cached under one series child (`c:tx`, `c:cat`,
     * `c:val`), keyed by point index.
     *
     * @return array<int, string>
     */
    private function cachedValues(\DOMElement $series, string $childName): array
    {
        $holder = $this->child($series, $childName);
        if (null === $holder) {
            return [];
        }

        $levels = iterator_to_array($this->descendants($holder, 'lvl'), false);
        if ([] !== $levels) {
            return $this->levelLabels($levels);
        }

        $values = [];
        foreach ($this->descendants($holder, 'pt') as $point) {
            $value = $this->child($point, 'v');
            if (null !== $value) {
                $values[(int) $point->getAttribute('idx')] = trim($value->textContent);
            }
        }
        if ([] !== $values) {
            ksort($values);

            return $values;
        }

        foreach ($this->descendants($holder, 'v') as $value) {
            $values[] = trim($value->textContent);
        }

        return $values;
    }

    /**
     * Category labels of a chart whose axis has levels (year, then quarter).
     * Each level numbers its points from zero again, the innermost level
     * first, and an outer level names a point only where its group starts.
     * The label of a point is its whole path: `2026 / Q1`.
     *
     * @param list<\DOMElement> $levels innermost first, as the deck stores them
     *
     * @return array<int, string>
     */
    private function levelLabels(array $levels): array
    {
        $byLevel = [];
        foreach ($levels as $level) {
            $points = [];
            foreach ($this->descendants($level, 'pt') as $point) {
                $value = $this->child($point, 'v');
                if (null !== $value) {
                    $points[(int) $point->getAttribute('idx')] = trim($value->textContent);
                }
            }
            ksort($points);
            $byLevel[] = $points;
        }

        // One pass: the points come in order, so each outer level only ever
        // moves forward to the group that started at or before the point.
        $outer = [];
        foreach (array_reverse(\array_slice($byLevel, 1)) as $points) {
            $outer[] = ['starts' => array_keys($points), 'names' => array_values($points), 'next' => 0, 'name' => ''];
        }

        $labels = [];
        foreach ($byLevel[0] ?? [] as $index => $name) {
            $path = [];
            foreach ($outer as $depth => $level) {
                while (isset($level['starts'][$level['next']]) && $level['starts'][$level['next']] <= $index) {
                    $level['name'] = $level['names'][$level['next']];
                    ++$level['next'];
                }
                $outer[$depth] = $level;
                if ('' !== $level['name']) {
                    $path[] = $level['name'];
                }
            }
            if ('' !== $name) {
                $path[] = $name;
            }
            $labels[$index] = implode(' / ', $path);
        }

        return $labels;
    }

    /**
     * The cached figure, digit for digit. A float round trip would turn
     * 0.00001 into 0 and drop digits of a long number, and the figure then
     * reaches an answer as a fact. Only the zeroes that pad a plain decimal
     * go (250000.50 reads 250000.5).
     */
    private function number(string $value): string
    {
        if (1 !== preg_match('/^-?\d+\.\d+$/', $value)) {
            return $value;
        }

        return rtrim(rtrim($value, '0'), '.');
    }

    /**
     * @param array<string, array{path: string, type: string}> $relations
     */
    private function notes(\ZipArchive $zip, array $relations): string
    {
        foreach ($relations as $relation) {
            if (!str_ends_with($relation['type'], '/notesSlide')) {
                continue;
            }

            $document = $this->part($zip, $relation['path']);
            if (null === $document) {
                return '';
            }

            $chunks = [];
            foreach ($this->descendants($document->documentElement, 'sp') as $shape) {
                if (\in_array($this->placeholderType($shape), self::FURNITURE_PLACEHOLDERS, true)) {
                    continue;
                }
                $body = $this->child($shape, 'txBody');
                if (null !== $body) {
                    array_push($chunks, ...$this->paragraphs($body));
                }
            }

            return implode(' ', $chunks);
        }

        return '';
    }

    /**
     * Every non-empty paragraph under a node, each as one line.
     *
     * @return list<string>
     */
    private function paragraphs(\DOMElement $node): array
    {
        $lines = [];
        foreach ($this->descendants($node, 'p') as $paragraph) {
            $text = '';
            foreach ($this->descendants($paragraph, 't', 'br') as $piece) {
                $text .= 'br' === $piece->localName ? ' ' : $piece->textContent;
            }
            $text = $this->oneLine($text);
            if ('' !== $text) {
                $lines[] = $text;
            }
        }

        return $lines;
    }

    private function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function placeholderType(\DOMElement $shape): string
    {
        foreach ($this->descendants($shape, 'ph') as $placeholder) {
            return $placeholder->getAttribute('type');
        }

        return '';
    }

    /**
     * Relationship id attributes carry a namespace prefix (`r:id`, `r:dm`).
     */
    private function relationshipId(\DOMElement $element, string $name): string
    {
        foreach ($element->attributes ?? [] as $attribute) {
            if ($attribute->localName === $name && '' !== (string) $attribute->prefix) {
                return $attribute->value;
            }
        }

        return $element->getAttribute($name);
    }

    /**
     * The relationships of one part: id => the part it points at and why.
     *
     * @return array<string, array{path: string, type: string}>
     */
    private function relationships(\ZipArchive $zip, string $partPath): array
    {
        $directory = \dirname($partPath);
        $document = $this->part($zip, $directory.'/_rels/'.basename($partPath).'.rels');
        if (null === $document) {
            return [];
        }

        $relations = [];
        foreach ($this->descendants($document->documentElement, 'Relationship') as $relationship) {
            if ('External' === $relationship->getAttribute('TargetMode')) {
                continue;
            }
            $relations[$relationship->getAttribute('Id')] = [
                'path' => $this->resolve($directory, $relationship->getAttribute('Target')),
                'type' => $relationship->getAttribute('Type'),
            ];
        }

        return $relations;
    }

    private function resolve(string $directory, string $target): string
    {
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : $directory.'/'.$target;

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                array_pop($segments);
            } elseif ('' !== $segment && '.' !== $segment) {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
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

    private function child(\DOMElement $parent, string $localName): ?\DOMElement
    {
        foreach ($this->children($parent, $localName) as $child) {
            return $child;
        }

        return null;
    }

    /**
     * @return \Generator<int, \DOMElement>
     */
    private function children(\DOMElement $parent, ?string $localName = null): \Generator
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && (null === $localName || $node->localName === $localName)) {
                yield $node;
            }
        }
    }

    /**
     * @return \Generator<int, \DOMElement> elements below `$root` with one of the local names, in document order
     */
    private function descendants(?\DOMElement $root, string ...$localNames): \Generator
    {
        if (null === $root) {
            return;
        }

        foreach ($root->getElementsByTagName('*') as $element) {
            if (\in_array($element->localName, $localNames, true)) {
                yield $element;
            }
        }
    }
}
