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

    public function readParts(string $absolutePath): ?array
    {
        return $this->tikaClient->readParts($absolutePath);
    }

    public function unpackToFile(string $absolutePath): ?string
    {
        return $this->tikaClient->unpackToFile($absolutePath);
    }
}
