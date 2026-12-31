<?php

declare(strict_types=1);

namespace App\Service\File\Office;

use App\Service\File\AddressedPictures;
use App\Service\File\ImageSignature;
use App\Service\File\WebpPicture;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Shared\Html as WordHtml;

/**
 * Hands the HTML of a document to PhpWord with every picture settled first.
 *
 * PhpWord opens whatever an `<img>` names, a web address as well as a file of
 * this server, and gives up on the whole document when it cannot. The text
 * comes from a model. So PhpWord only ever sees pictures that were loaded
 * here; any other becomes a link to its address, or its description where
 * there is no web address.
 *
 * PhpWord also decodes entities before it reads the tags, so a tag spelled
 * with entities counts. That is why the HTML is read the same way here and
 * passed on as what was read, not searched for `<img`.
 */
final class DocxHtml
{
    /** The text width of the page ({@see DocxStyleSheet::sectionSettings()}), in CSS pixels. */
    private const PAGE_WIDTH = 600;

    private const KEPT_ENTITIES = ['&lt;' => '_lt_', '&gt;' => '_gt_', '&amp;' => '_amp_', '&quot;' => '_quot_'];

    /** @var list<string> */
    private array $temporary = [];

    public function __construct(private readonly AddressedPictures $pictures)
    {
    }

    /**
     * @throws \RuntimeException when the HTML is not well formed
     */
    public function addTo(Section $section, string $html): void
    {
        WordHtml::addHtml($section, $this->settled($html), false, false);
    }

    /** Call once the document is saved: until then it reads the pictures from disk. */
    public function cleanUp(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        $this->temporary = [];
    }

    private function settled(string $html): string
    {
        $dom = self::read($html);
        foreach (iterator_to_array($dom->getElementsByTagName('*'), false) as $node) {
            if ('img' === strtolower((string) $node->localName)) {
                $node->parentNode?->replaceChild($this->standIn($dom, $node), $node);
            }
        }

        $settled = '';
        foreach ($dom->documentElement->childNodes ?? [] as $child) {
            $settled .= $dom->saveXML($child);
        }

        return $settled;
    }

    /** As {@see WordHtml::addHtml()} reads it. */
    private static function read(string $html): \DOMDocument
    {
        $html = strtr(self::closeVoidTags(str_replace(["\n", "\r"], '', $html)), self::KEPT_ENTITIES);
        $html = str_replace('&', '&amp;', html_entity_decode($html, \ENT_QUOTES, 'UTF-8'));
        $html = strtr($html, array_flip(self::KEPT_ENTITIES));

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $read = $dom->loadXML('<body>'.$html.'</body>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$read) {
            throw new \RuntimeException('The HTML of the document is not well formed');
        }
        $dom->encoding = 'UTF-8';

        return $dom;
    }

    private function standIn(\DOMDocument $dom, \DOMElement $picture): \DOMNode
    {
        $address = trim($picture->getAttribute('src'));
        $path = $this->loaded($address);
        if (null !== $path) {
            $element = $dom->createElement('img');
            $element->setAttribute('src', $path);
            $element->setAttribute('width', (string) self::width($path, $picture->getAttribute('width')));

            return $element;
        }

        $description = trim($picture->getAttribute('alt'));
        if (1 !== preg_match('#^https?://#i', $address)) {
            return $dom->createTextNode($description);
        }
        $label = $dom->createTextNode('' !== $description ? $description : $address);
        for ($parent = $picture->parentNode; null !== $parent; $parent = $parent->parentNode) {
            if ('a' === $parent->nodeName) {
                return $label;
            }
        }
        $link = $dom->createElement('a');
        $link->setAttribute('href', $address);
        $link->appendChild($label);

        return $link;
    }

    private function loaded(string $address): ?string
    {
        $bytes = $this->pictures->bytes($address);
        $path = null === $bytes ? false : tempnam(sys_get_temp_dir(), 'ooxml_image_');
        if (null === $bytes || false === $path) {
            return null;
        }
        $this->temporary[] = $path;
        if (false === file_put_contents($path, $bytes)) {
            return null;
        }
        if (ImageSignature::WEBP !== ImageSignature::of($bytes)) {
            return $path;
        }
        try {
            return $this->temporary[] = WebpPicture::toPng($path);
        } catch (\RuntimeException) {
            return null;
        }
    }

    private static function width(string $path, string $wanted): int
    {
        $own = (int) (getimagesize($path)[0] ?? self::PAGE_WIDTH);
        $asked = 1 === preg_match('/^(\d+)(?:px)?$/', trim($wanted), $match) ? (int) $match[1] : 0;

        return min(self::PAGE_WIDTH, $asked > 0 ? $asked : $own);
    }

    /**
     * Models leave `<br>`, `<hr>` and `<img …>` open, which XML does not allow.
     */
    private static function closeVoidTags(string $html): string
    {
        return preg_replace('/<(br|hr|img)(\s[^>]*?)?\s*(?<!\/)>/i', '<$1$2/>', $html) ?? $html;
    }
}
