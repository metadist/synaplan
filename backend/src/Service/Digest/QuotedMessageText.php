<?php

declare(strict_types=1);

namespace App\Service\Digest;

use App\Entity\Message;
use App\Service\Knowledge\CitationTags;
use App\Service\Message\AiResponseSanitizer;

/**
 * The text of a message that a turn may quote, and the title its
 * `[Message:ID]` badge shows when the message has no digest.
 *
 * The live turn and the reload of the badge both read it here, so the
 * badge keeps its title after a page reload.
 */
final class QuotedMessageText
{
    private const TITLE_MAX_CHARS = 120;

    private const EMPTY_TITLE = '(empty)';

    /**
     * Chat text plus extracted file text — file-only messages have an empty
     * `text` but still carry a digestable body in `fileText`. An AI answer
     * loses its stored `<think>` block: the reasoning is not what the user
     * was told, and it must not become a reference title or excerpt. It
     * also loses its `[Memory:ID]` and `[Message:ID]` citations: quoted in
     * another chat they are ids the model copies, of memories that may be
     * gone by then (#3527).
     */
    public static function body(Message $message): string
    {
        $text = trim(CitationTags::strip(AiResponseSanitizer::transcriptText(
            $message->getText(),
            $message->getDirection(),
            $message->getProviderIndex(),
        )));
        $fileText = trim($message->getFileText());
        if ('' === $fileText) {
            return $text;
        }

        return '' !== $text ? $text."\n".$fileText : $fileText;
    }

    /**
     * The start of the body, at most 120 characters.
     */
    public static function title(Message $message): string
    {
        $text = self::body($message);
        if ('' === $text) {
            return self::EMPTY_TITLE;
        }

        return mb_strlen($text) > self::TITLE_MAX_CHARS
            ? mb_substr($text, 0, self::TITLE_MAX_CHARS - 3).'…'
            : $text;
    }
}
