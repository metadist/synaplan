<?php

declare(strict_types=1);

namespace App\Service\File\Office;

use App\Service\File\AddressedPictures;
use App\Service\File\ImageSignature;
use App\Service\File\WebpPicture;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Shared\Html as WordHtml;

/**
 * Puts the Markdown of one document into Word, every picture settled first.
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
final class DocxMarkdown
{
    /** The text width of the page ({@see DocxStyleSheet::sectionSettings()}), in CSS pixels. */
    private const PAGE_WIDTH = 600;

    private const KEPT_ENTITIES = ['&lt;' => '_lt_', '&gt;' => '_gt_', '&amp;' => '_amp_', '&quot;' => '_quot_'];

    /** Control characters: one of them, copied along from a PDF, makes the whole text unreadable. */
    private const NOT_IN_XML = '/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/';

    /** A picture as Markdown and as a tag, its address first. */
    private const PICTURE = '/(?|!\[[^\]]*\]\(\s*<?([^\s)>]+)|<img\b[^>]*?\bsrc\s*=\s*["\']([^"\']+))/i';

    /** @var list<string> */
    private array $temporary = [];

    public function __construct(private readonly AddressedPictures $pictures)
    {
    }

    /**
     * HTML in the Markdown is used as such. Where it is not well formed
     * ("Dear <Name>,"), its tags are shown as the text they are.
     *
     * @throws \RuntimeException when the text cannot stand in an XML document at all
     */
    public function addTo(Section $section, string $markdown): void
    {
        $dom = self::read((new \Parsedown())->text($markdown))
            ?? self::read(self::withLineBreaks((new \Parsedown())->setMarkupEscaped(true)->text($markdown)))
            ?? throw new \RuntimeException('The text of the document cannot be read as HTML');

        WordHtml::addHtml($section, $this->settled($dom), false, false);
    }

    /** The document holds the bare text after all, without any picture it names. */
    public function gaveUp(string $markdown): void
    {
        preg_match_all(self::PICTURE, $markdown, $named);
        foreach ($named[1] as $address) {
            $this->pictures->leaveOut(html_entity_decode($address));
        }
    }

    /** Call once the document is saved: until then it reads the pictures from disk. */
    public function cleanUp(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        $this->temporary = [];
    }

    private function settled(\DOMDocument $dom): string
    {
        foreach (iterator_to_array($dom->getElementsByTagName('*'), false) as $node) {
            if ('img' === strtolower((string) $node->localName)) {
                $this->settle($dom, $node);
            }
        }

        $settled = '';
        foreach ($dom->documentElement->childNodes ?? [] as $child) {
            $settled .= $dom->saveXML($child);
        }

        // PhpWord joins the words around a line end.
        return str_replace("\n", ' ', $settled);
    }

    /** The HTML as {@see WordHtml::addHtml()} reads it, or null when it is not well formed. */
    private static function read(string $html): ?\DOMDocument
    {
        $html = strtr(self::closeVoidTags(str_replace(["\n", "\r"], '', $html)), self::KEPT_ENTITIES);
        $html = str_replace('&', '&amp;', html_entity_decode($html, \ENT_QUOTES, 'UTF-8'));
        $html = strtr($html, array_flip(self::KEPT_ENTITIES));
        $html = preg_replace(self::NOT_IN_XML, '', $html) ?? $html;

        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $read = $dom->loadXML('<body>'.$html.'</body>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $dom->encoding = 'UTF-8';

        return $read ? $dom : null;
    }

    private function settle(\DOMDocument $dom, \DOMElement $picture): void
    {
        $address = trim($picture->getAttribute('src'));
        $description = trim($picture->getAttribute('alt'));
        $link = self::linkAround($picture);
        $path = $this->loaded($address);

        if (null === $path) {
            $picture->parentNode?->replaceChild(self::inWords($dom, $address, $description, null !== $link), $picture);

            return;
        }
        $element = $dom->createElement('img');
        $element->setAttribute('src', $path);
        $element->setAttribute('width', (string) self::width($path, $picture));
        if (null === $link) {
            $picture->parentNode?->replaceChild($element, $picture);

            return;
        }
        // PhpWord writes the text of a link and nothing else in it, so the
        // picture goes in front and the link keeps words to click on.
        $link->parentNode?->insertBefore($element, $link);
        $picture->parentNode?->removeChild($picture);
        if ('' === trim($link->textContent)) {
            $link->appendChild($dom->createTextNode('' !== $description ? $description : $link->getAttribute('href')));
        }
    }

    private static function inWords(\DOMDocument $dom, string $address, string $description, bool $inLink): \DOMNode
    {
        if (!AddressedPictures::isWeb($address)) {
            return $dom->createTextNode($description);
        }
        $words = $dom->createTextNode('' !== $description ? $description : $address);
        if ($inLink) {
            return $words;
        }
        $link = $dom->createElement('a');
        $link->setAttribute('href', $address);
        $link->appendChild($words);

        return $link;
    }

    private static function linkAround(\DOMElement $picture): ?\DOMElement
    {
        for ($parent = $picture->parentNode; $parent instanceof \DOMElement; $parent = $parent->parentNode) {
            if ('a' === $parent->nodeName) {
                return $parent;
            }
        }

        return null;
    }

    private function loaded(string $address): ?string
    {
        $bytes = $this->pictures->bytes($address);
        $path = null === $bytes ? false : tempnam(sys_get_temp_dir(), 'word_picture_');
        if (null === $bytes || false === $path) {
            return null;
        }
        $this->temporary[] = $path;
        try {
            if (false === file_put_contents($path, $bytes)) {
                throw new \RuntimeException('A picture for the document could not be written');
            }

            return ImageSignature::WEBP === ImageSignature::of($bytes) ? $this->temporary[] = WebpPicture::toPng($path) : $path;
        } catch (\RuntimeException) {
            $this->pictures->leaveOut($address);

            return null;
        }
    }

    /** In CSS pixels: as wide or as high as the text asks for, never wider than the page. */
    private static function width(string $path, \DOMElement $picture): int
    {
        [$width, $height] = getimagesize($path) ?: [self::PAGE_WIDTH, self::PAGE_WIDTH];
        $asked = self::pixels($picture->getAttribute('width'))
            ?? (int) round((self::pixels($picture->getAttribute('height')) ?? $height) * $width / $height);

        return max(1, min(self::PAGE_WIDTH, $asked));
    }

    private static function pixels(string $size): ?int
    {
        return 1 === preg_match('/^([1-9]\d{0,4})(?:px)?$/', trim($size), $match) ? (int) $match[1] : null;
    }

    /**
     * Models leave `<br>`, `<hr>` and `<img …>` open, which XML does not allow.
     */
    private static function closeVoidTags(string $html): string
    {
        return preg_replace('/<(br|hr|img)(\s[^>]*?)?\s*(?<!\/)>/i', '<$1$2/>', $html) ?? $html;
    }

    /** `<br>` is the one tag Markdown has no sign for, in a table cell above all. In code it is text. */
    private static function withLineBreaks(string $escaped): string
    {
        return preg_replace('~<code\b.*?</code>(*SKIP)(*FAIL)|&lt;br\s*/?&gt;~is', '<br/>', $escaped) ?? $escaped;
    }
}
