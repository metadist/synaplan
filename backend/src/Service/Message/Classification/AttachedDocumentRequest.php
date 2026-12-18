<?php

declare(strict_types=1);

namespace App\Service\Message\Classification;

use App\Entity\File;
use App\Entity\Message;
use App\Model\FileCategory;
use App\Service\File\FileGenerationEnvelope;
use App\Service\File\FileTypeResolver;

/**
 * A turn that wants an attached document back as a PDF or office file.
 *
 * Cleaning a scan ("begradigen", "Hintergrund weiß") reads like a picture
 * edit, and "als PDF" reads like a plain export. Neither produces the
 * document: an image model cannot write a PDF, and exporting a PDF leaves
 * the scan as it is. These turns are rebuilt from the extracted text.
 */
final class AttachedDocumentRequest
{
    /** Above this, the model is asked to retype a document it will truncate. */
    public const MIN_COPY_CHARS = 1500;

    public static function rewrites(Message $message, string $text): bool
    {
        return self::asksForDocument($text)
            && self::hasDocument($message)
            && !self::isDataGraphic($text)
            && (self::sourceIsPdf($message) || self::asksToRebuild($text) || self::asksForLayout($text));
    }

    /**
     * skip: let the model write the file. empty: there is nothing to write.
     * copy: the extracted text is the document.
     */
    public static function copyAction(Message $message): string
    {
        $text = (string) $message->getText();
        if (!self::rewrites($message, $text) || self::asksToSummarize($text)) {
            return 'skip';
        }
        $body = self::sourceText($message);

        return '' === $body ? 'empty' : (mb_strlen($body) < self::MIN_COPY_CHARS ? 'skip' : 'copy');
    }

    public static function sourceText(Message $message): string
    {
        $parts = [];
        foreach ($message->getFiles() as $file) {
            if (!self::fileIsDocument($file)) {
                continue;
            }
            $text = trim($file->getFileText());
            if ('' !== $text && !in_array($text, $parts, true)) {
                $parts[] = $text;
            }
        }
        if ($message->getFile() > 0 && self::extensionIsDocument($message->getFileType())) {
            $legacy = trim($message->getFileText());
            if ('' !== $legacy && !in_array($legacy, $parts, true)) {
                array_unshift($parts, $legacy);
            }
        }

        return implode("\n\n", $parts);
    }

    public static function wantsPdf(string $text): bool
    {
        return 1 === preg_match('/\bpdfs?\b/iu', $text);
    }

    public static function keepsCodeRun(string $text): bool
    {
        if (self::asksToRebuild($text)) {
            return false;
        }
        $namesRuntime = 1 === preg_match('/\b(python|node\.?js|node|javascript|script|code|program)\b/i', $text);
        if (!$namesRuntime) {
            return false;
        }

        return 1 === preg_match('/\b(run|execute|compute|apply|process|führe|ausführen|ausfuehren)\b/iu', $text);
    }

    public static function asksForDocument(string $text): bool
    {
        if (null !== FileGenerationEnvelope::requestedFormat($text)) {
            return true;
        }
        if (1 === preg_match('/\bword[\s-]dokument\b|\bword[\s-]datei\b/iu', $text)) {
            return true;
        }
        if (1 !== preg_match('/\bpdfs?\b/iu', $text)) {
            return false;
        }

        return 1 === preg_match('/\b(neue[rsnm]?|neues|erstell\w*|erzeug\w*|mach\w*|export\w*|konvert\w*|umwandel\w*|als|daraus|hieraus|dokument)\b/iu', $text);
    }

    public static function asksToRebuild(string $text): bool
    {
        return 1 === preg_match(
            '/\b(?:extrah\w*|begradig\w*|unreinheit\w*|scan\w*|bogen|formular\w*|hintergrund)\b'
            .'|\bgesamte[rn]?\s+text\b|\bkomplette[rn]?\s+inhalt\b'
            .'|\b(?:original\w*|vollständig\w*|vollstaendig\w*)\b.{0,40}\b(?:behalten|erhalten|bleiben)\b'
            .'|\b(?:behalten|erhalten)\b.{0,30}\b(?:original\w*|bogen|text|inhalt)\b/iu',
            $text,
        );
    }

    public static function asksForLayout(string $text): bool
    {
        return 1 === preg_match(
            '/\b(?:anordnen|anordnung|rechtsbündig\w*|rechtsbuendig\w*|untereinander|zeilenabstand|überschrift|ueberschrift)\b/iu',
            $text,
        );
    }

    /** A summary or a translation is a new text, not the attached document again. */
    public static function asksToSummarize(string $text): bool
    {
        return 1 === preg_match('/\b(?:zusammenfass\w*|summar\w*|übersetz\w*|uebersetz\w*|translat\w*)\b|\bfasse?\b.{0,40}\bzusammen\b/iu', $text);
    }

    private static function isDataGraphic(string $text): bool
    {
        return 1 === preg_match(
            '/diagramm|chart|stempel|wasserzeichen|watermark|\bstamp\b|filigran|(?:bar|pie|line)\s+chart/iu',
            $text,
        );
    }

    private static function hasDocument(Message $message): bool
    {
        if ($message->getFile() > 0 && self::extensionIsDocument($message->getFileType())) {
            return true;
        }
        foreach ($message->getFiles() as $file) {
            if (self::fileIsDocument($file)) {
                return true;
            }
        }

        return false;
    }

    private static function sourceIsPdf(Message $message): bool
    {
        if ($message->getFile() > 0 && 'pdf' === strtolower($message->getFileType())) {
            return true;
        }
        foreach ($message->getFiles() as $file) {
            if ('pdf' === strtolower(FileTypeResolver::resolveExtension($file->getFileType() ?: '', $file->getFileName()))) {
                return true;
            }
        }

        return false;
    }

    private static function fileIsDocument(File $file): bool
    {
        return self::extensionIsDocument(FileTypeResolver::resolveExtension($file->getFileType() ?: '', $file->getFileName()));
    }

    private static function extensionIsDocument(string $extension): bool
    {
        return FileCategory::Document === FileTypeResolver::resolveCategory($extension);
    }
}
