<?php

declare(strict_types=1);

namespace App\Plug\Extraction\Adapter;

use App\Service\File\Mail\MailPartsSource;
use App\Service\File\TikaClient;

/**
 * Wraps {@see TikaClient} for the mail reader: `/rmeta/text` and `/unpack`.
 *
 * @internal
 */
final readonly class TikaMailParts implements MailPartsSource
{
    public function __construct(private TikaClient $tikaClient)
    {
    }

    public function isEnabled(): bool
    {
        return $this->tikaClient->isEnabled();
    }

    public function readParts(string $absolutePath, string $contentType): ?array
    {
        return $this->tikaClient->readParts($absolutePath, $contentType);
    }

    public function unpackToFile(string $absolutePath, string $contentType): ?string
    {
        return $this->tikaClient->unpackToFile($absolutePath, $contentType);
    }
}
