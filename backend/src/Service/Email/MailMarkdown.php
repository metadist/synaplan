<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * Parsedown for a mail: a picture becomes a link to its address.
 *
 * A mail program loads a picture as soon as the mail is opened. The text comes
 * from a model that may have read a mail, a file or a web page before, and the
 * address of a picture can carry what was read. A link is another matter: the
 * reader opens it. The research export does the same
 * ({@see \App\Service\Research\Export\ExportMarkdown}).
 */
final class MailMarkdown extends \Parsedown
{
    /** A picture as it stands inside the text of a link. */
    private const PICTURE = '/!\[([^\]]*)\]\([^)]*\)/';

    public function __construct()
    {
        $this->setSafeMode(true);
    }

    /**
     * @param array{text: string, context: string} $Excerpt
     *
     * @return array{extent: int, element: array<string, mixed>}|null
     */
    protected function inlineImage($Excerpt): ?array
    {
        if ('[' !== ($Excerpt['text'][1] ?? '')) {
            return null;
        }
        $link = $this->inlineLink(['text' => substr($Excerpt['text'], 1)] + $Excerpt);

        return null === $link ? null : ['extent' => $link['extent'] + 1] + $link;
    }

    /**
     * A picture inside a link gives its words to the link. A link without
     * words shows its address, so nothing the text names goes missing.
     *
     * @param array{text: string, context: string} $Excerpt
     *
     * @return array{extent: int, element: array<string, mixed>}|null
     */
    protected function inlineLink($Excerpt): ?array
    {
        $link = parent::inlineLink($Excerpt);
        if (null === $link) {
            return null;
        }
        $words = (string) preg_replace(self::PICTURE, '$1', $link['element']['handler']['argument']);
        $link['element']['handler']['argument'] = '' !== trim($words) ? $words : (string) $link['element']['attributes']['href'];

        return $link;
    }
}
