<?php

declare(strict_types=1);

namespace App\Service\Document\InFile;

/**
 * The text Word fills in by itself: the number of a page, a date, a sum. Word
 * writes it anew whenever it likes, so a change there would not last. The
 * words of a link, a table of contents or a reference are text like any other.
 */
final readonly class FixedFields
{
    private const TEXT = '/^\s*(?:HYPERLINK|TOC|INDEX|FORMTEXT|QUOTE|CITATION|BIBLIOGRAPHY|REF\b(?!.*\\\\[nprw]\b))/is';

    /** @param \SplObjectStorage<\DOMElement, null> $pieces */
    private function __construct(private \SplObjectStorage $pieces)
    {
    }

    /** A field can begin in one paragraph and end in another, so the whole part is read. */
    public static function in(\DOMDocument $part): self
    {
        /** @var \SplObjectStorage<\DOMElement, null> $pieces */
        $pieces = new \SplObjectStorage();
        /** @var list<array{says: string, shows: bool}> $open the fields around the place, the outer one first */
        $open = [];
        foreach ($part->getElementsByTagName('*') as $element) {
            $last = array_key_last($open);
            switch ($element->localName) {
                case 'fldChar':
                    $type = self::attribute($element, 'fldCharType');
                    if ('begin' === $type) {
                        $open[] = ['says' => '', 'shows' => false];
                    } elseif (null !== $last && 'separate' === $type) {
                        $open[$last]['shows'] = true;
                    } elseif (null !== $last && 'end' === $type) {
                        array_pop($open);
                    }
                    break;
                case 'instrText':
                    if (null !== $last && !$open[$last]['shows']) {
                        $open[$last]['says'] .= $element->textContent;
                    }
                    break;
                case 't':
                    if (array_any($open, static fn (array $field): bool => !$field['shows'] || self::isFixed($field['says']))) {
                        $pieces->offsetSet($element);
                    }
                    break;
            }
        }

        return new self($pieces);
    }

    public function holds(\DOMElement $piece): bool
    {
        return $this->pieces->offsetExists($piece);
    }

    /** A field in one element, as Word writes the simple ones and PowerPoint all of them. */
    public static function isOne(\DOMElement $element): bool
    {
        return 'fld' === $element->localName || ('fldSimple' === $element->localName && self::isFixed(self::attribute($element, 'instr')));
    }

    private static function isFixed(string $instruction): bool
    {
        return 1 !== preg_match(self::TEXT, $instruction);
    }

    private static function attribute(\DOMElement $element, string $name): string
    {
        foreach ($element->attributes as $attribute) {
            if ($name === $attribute->localName) {
                return $attribute->value;
            }
        }

        return '';
    }
}
