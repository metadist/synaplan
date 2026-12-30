<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Service\File\Mail\MailLineage;

/**
 * Provenance + lifecycle options for an upload (hosting-partner CORE-4).
 *
 * Groups the growing set of ingest knobs an integration passes alongside the
 * binary so the upload pipeline signatures stay readable:
 *
 *  - source / originalName  provenance (where the file came from + its name).
 *  - sourceId / sourceEtag  external identity + version for in-place sync.
 *  - overwrite              replace the existing file for (user, source,
 *                           sourceId) instead of creating a duplicate row.
 *  - retainSource           when false, discard the stored binary after a
 *                           successful vectorization (the external system stays
 *                           the source of truth; Synaplan keeps text + vectors).
 *  - mail                   set for an attachment of a mail file: how deep it
 *                           sits, and the file count the whole mail has left.
 *  - indexUntil             when the request stops indexing itself and leaves
 *                           the rest to a worker; shared by every file of it.
 */
final class UploadOptions
{
    public private(set) ?float $indexUntil = null;

    public function __construct(
        public readonly string $source = 'web_upload',
        public readonly ?string $originalName = null,
        public readonly ?string $sourceId = null,
        public readonly ?string $sourceEtag = null,
        public readonly bool $overwrite = false,
        public readonly bool $retainSource = true,
        public readonly ?int $vectorizeModelId = null,
        public readonly ?string $sourceInstance = null,
        public readonly ?bool $keepSynced = null,
        public readonly ?MailLineage $mail = null,
    ) {
    }

    /** The same options with an end for the indexing, unless they name one already. */
    public function indexedBy(?float $until): self
    {
        $options = clone $this;
        $options->indexUntil ??= $until;

        return $options;
    }

    public const UPLOAD_SOURCES = [
        'web_upload',
        'chat_attachment',
        'outlook',
        'nextcloud',
        'opencloud',
        'owncloud',
        'whatsapp',
        'telegram',
        'widget',
        'api',
        'notion',
    ];

    /**
     * Normalize a raw provenance source to the upload whitelist, refusing
     * server-only sources ('generated', 'compute') from client uploads.
     */
    public static function normalizeSource(string $source): string
    {
        return in_array($source, self::UPLOAD_SOURCES, true) ? $source : 'web_upload';
    }
}
