<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * Shared Markdown → HTML conversion for outbound mail.
 *
 * Safe-mode Parsedown: no raw HTML from the model, and a picture becomes a link
 * ({@see MailMarkdown}). Callers that still need to append a footer use
 * {@see toFragment()} then {@see wrapDocument()}.
 */
final readonly class MarkdownEmailFormatter
{
    /**
     * @param array<string, string> $literals text by its placeholder in the Markdown; it is put in as it stands, after the conversion
     */
    public function toFragment(string $markdown, array $literals = []): string
    {
        return strtr((new MailMarkdown())->text($markdown), array_map(
            static fn (string $text): string => htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'),
            $literals,
        ));
    }

    public function wrapDocument(string $html): string
    {
        return '<!DOCTYPE html><html><body>'.$html.'</body></html>';
    }

    public function toHtml(string $markdown): string
    {
        return $this->wrapDocument($this->toFragment($markdown));
    }
}
