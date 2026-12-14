<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Model\FileTypes;

/**
 * One file that belongs to a conversation, described the way every consumer
 * needs it: a stable reference the model can name, an on-disk path a provider
 * can read, and enough metadata to decide whether it is the file the user just
 * talked about.
 *
 * Produced exclusively by {@see ConversationFileCatalog} so the offered
 * references and the accepted ones can never drift apart.
 */
final class ConversationFile
{
    public const ORIGIN_ATTACHED = 'attached';
    public const ORIGIN_GENERATED = 'generated';
    public const ORIGIN_UPLOADED = 'uploaded';

    public const CATEGORY_IMAGE = 'image';
    public const CATEGORY_DOCUMENT = 'document';
    public const CATEGORY_AUDIO = 'audio';
    public const CATEGORY_VIDEO = 'video';
    public const CATEGORY_OTHER = 'other';

    /**
     * Stored MIME (`video/webm`, `audio/webm`, …). Empty when the row was
     * synthesised without a File entity. Authoritative for ambiguous
     * containers such as webm.
     */
    public string $mime = '';

    /**
     * @param string   $reference     marker payload, e.g. `file:42` or `attached:1`
     * @param string   $displayName   single-line safe name shown to the model
     * @param string   $category      one of the CATEGORY_* constants
     * @param string   $origin        one of the ORIGIN_* constants
     * @param string   $absolutePath  validated path inside the upload dir
     * @param string   $relativePath  upload-dir-relative path as stored in BFILES
     * @param int|null $fileId        BFILES.BID, null for legacy path-only entries
     * @param int|null $messageId     message the file belongs to
     * @param string   $direction     `IN` / `OUT` of that message, empty when unknown
     * @param string   $extractedText Tika/Whisper text already stored on BFILES
     */
    public function __construct(
        public readonly string $reference,
        public readonly string $displayName,
        public readonly string $category,
        public readonly string $origin,
        public readonly string $absolutePath,
        public readonly string $relativePath,
        public readonly ?int $fileId = null,
        public readonly ?int $messageId = null,
        public readonly string $direction = '',
        public readonly string $extractedText = '',
    ) {
    }

    /**
     * Category of a stored path. Static so prompt-building code can label a
     * file without pulling in the catalog service.
     */
    public static function categoryForPath(string $path): string
    {
        $category = FileTypes::conversationCategory(strtolower(pathinfo($path, PATHINFO_EXTENSION)));

        return null === $category ? self::CATEGORY_OTHER : $category->value;
    }

    public function isImage(): bool
    {
        return self::CATEGORY_IMAGE === $this->category;
    }

    public function isGenerated(): bool
    {
        return self::ORIGIN_GENERATED === $this->origin;
    }

    public function isDocument(): bool
    {
        return self::CATEGORY_DOCUMENT === $this->category;
    }
}
