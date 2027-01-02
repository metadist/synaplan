<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

use App\Service\Document\DocumentKind;

/**
 * A .docx or .pptx as the ZIP of XML it is. Only the parts with text are
 * opened, and only the changed ones are written back: every picture, style and
 * setting in the file stays byte for byte as it was.
 *
 * Elements are matched by local name, so files in the strict and in the
 * transitional format read the same.
 */
final class OfficePackage
{
    /** The text of a file, all parts together. No real file has this much; a bigger one is not opened. */
    private const MAX_TEXT_BYTES = 32 * 1024 * 1024;

    /** End of the content type => what the part is called towards the model. */
    private const WORD_AREAS = [
        'wordprocessingml.document.main+xml' => 'Body',
        'wordprocessingml.header+xml' => 'Header',
        'wordprocessingml.footer+xml' => 'Footer',
        'wordprocessingml.footnotes+xml' => 'Footnotes',
        'wordprocessingml.endnotes+xml' => 'Endnotes',
    ];
    private const SLIDE = 'presentationml.slide+xml';

    /** @var array<string, true> */
    private array $changed = [];

    /**
     * @param array<string, array{area: string, document: \DOMDocument}> $parts by the name of the part, in reading order
     */
    private function __construct(
        private readonly string $path,
        private readonly array $parts,
    ) {
    }

    public function __destruct()
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /** Null for any other file, and for one whose text cannot be read completely. */
    public static function open(string $absolutePath): ?self
    {
        $snapshot = self::snapshot($absolutePath);
        if (null === $snapshot) {
            return null;
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($snapshot, \ZipArchive::RDONLY)) {
            unlink($snapshot);

            return null;
        }
        try {
            $parts = [];
            $bytes = 0;
            foreach (self::areas($zip) as $name => $area) {
                $bytes += $zip->statName($name)['size'] ?? 0;
                $document = $bytes > self::MAX_TEXT_BYTES ? null : self::read($zip, $name);
                if (null === $document) {
                    unlink($snapshot);

                    return null;
                }
                $parts[$name] = ['area' => $area, 'document' => $document];
            }
            if ([] === $parts) {
                unlink($snapshot);

                return null;
            }

            return new self($snapshot, $parts);
        } finally {
            $zip->close();
        }
    }

    /** A copy of the bytes as they were opened, so a later save of the source cannot mix with the edited text. */
    private static function snapshot(string $absolutePath): ?string
    {
        if (!is_file($absolutePath)) {
            return null;
        }
        $snapshot = sys_get_temp_dir().'/office-snap-'.bin2hex(random_bytes(8));
        if (!copy($absolutePath, $snapshot)) {
            return null;
        }

        return $snapshot;
    }

    /** @return array<string, array{area: string, document: \DOMDocument}> */
    public function parts(): array
    {
        return $this->parts;
    }

    /** docx or pptx */
    public function format(): string
    {
        $first = $this->parts[array_key_first($this->parts)] ?? null;

        return str_starts_with($first['area'] ?? '', 'Slide') ? DocumentKind::PPTX : DocumentKind::DOCX;
    }

    public function touch(\DOMNode $node): void
    {
        foreach ($this->parts as $name => $part) {
            if ($part['document'] === $node->ownerDocument) {
                $this->changed[$name] = true;
            }
        }
    }

    /** @throws \RuntimeException when the copy cannot be written */
    public function saveAs(string $absolutePath): void
    {
        $zip = new \ZipArchive();
        if (!copy($this->path, $absolutePath) || true !== $zip->open($absolutePath)) {
            throw new \RuntimeException('The copy of the document could not be written');
        }
        $isWritten = true;
        foreach (array_keys($this->changed) as $name) {
            $isWritten = $zip->addFromString($name, (string) $this->parts[$name]['document']->saveXML()) && $isWritten;
        }
        if (!$zip->close() || !$isWritten) {
            throw new \RuntimeException('The changes of the document could not be written');
        }
    }

    /** @return array<string, string> name of the part => area */
    private static function areas(\ZipArchive $zip): array
    {
        $word = [];
        $slides = [];
        foreach (self::types($zip) as $name => $type) {
            if (str_ends_with($type, self::SLIDE)) {
                $slides[] = $name;
            }
            foreach (array_keys(self::WORD_AREAS) as $order => $suffix) {
                if (str_ends_with($type, $suffix)) {
                    $word[$order][] = $name;
                }
            }
        }
        if (isset($word[0])) {
            ksort($word);
            $areas = [];
            foreach ($word as $order => $names) {
                $areas += array_fill_keys($names, array_values(self::WORD_AREAS)[$order]);
            }

            return $areas;
        }
        $areas = [];
        foreach (self::inShowOrder($zip, $slides) as $index => $name) {
            $areas[$name] = 'Slide '.($index + 1);
        }

        return $areas;
    }

    /**
     * What each part is. Some programs say it only for the ending of its name.
     *
     * @return array<string, string> name of the part => its content type
     */
    private static function types(\ZipArchive $zip): array
    {
        $types = [];
        $byEnding = [];
        foreach (self::read($zip, '[Content_Types].xml')?->getElementsByTagName('*') ?? [] as $entry) {
            if ('Override' === $entry->localName) {
                $types[ltrim($entry->getAttribute('PartName'), '/')] = $entry->getAttribute('ContentType');
            } elseif ('Default' === $entry->localName) {
                $byEnding[strtolower($entry->getAttribute('Extension'))] = $entry->getAttribute('ContentType');
            }
        }
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $name = (string) $zip->getNameIndex($index);
            $types[$name] ??= $byEnding[strtolower(pathinfo($name, \PATHINFO_EXTENSION))] ?? '';
        }

        return $types;
    }

    /**
     * The order of the slides stands in presentation.xml, not in their names.
     *
     * @param list<string> $slides
     *
     * @return list<string>
     */
    private static function inShowOrder(\ZipArchive $zip, array $slides): array
    {
        $targets = [];
        foreach (self::read($zip, 'ppt/_rels/presentation.xml.rels')?->getElementsByTagName('*') ?? [] as $relation) {
            $targets[$relation->getAttribute('Id')] = self::partAt('ppt/presentation.xml', $relation->getAttribute('Target'));
        }
        $ordered = [];
        foreach (self::read($zip, 'ppt/presentation.xml')?->getElementsByTagName('*') ?? [] as $element) {
            if ('sldId' !== $element->localName) {
                continue;
            }
            foreach ($element->attributes as $attribute) {
                if ('' !== (string) $attribute->prefix && 'id' === $attribute->localName && isset($targets[$attribute->value])) {
                    $ordered[] = $targets[$attribute->value];
                }
            }
        }
        natsort($slides);

        return array_values(array_unique([...array_intersect($ordered, $slides), ...$slides]));
    }

    /** The name of the part that another one calls by that address, as it stands in the archive. */
    public static function partAt(string $from, string $address): string
    {
        $path = [];
        foreach (explode('/', str_starts_with($address, '/') ? $address : \dirname($from).'/'.$address) as $step) {
            match ($step) {
                '', '.' => null,
                '..' => array_pop($path),
                default => $path[] = $step,
            };
        }

        return implode('/', $path);
    }

    private static function read(\ZipArchive $zip, string $name): ?\DOMDocument
    {
        $stat = $zip->statName($name);
        if (false === $stat || $stat['size'] > self::MAX_TEXT_BYTES) {
            return null;
        }
        $xml = $zip->getFromName($name);
        // Office never writes a document type; one in the file is an attack on the parser.
        if (false === $xml || '' === $xml || false !== stripos($xml, '<!DOCTYPE')) {
            return null;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $isLoaded = $document->loadXML($xml, \LIBXML_NONET | \LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $isLoaded && null !== $document->documentElement ? $document : null;
    }
}
