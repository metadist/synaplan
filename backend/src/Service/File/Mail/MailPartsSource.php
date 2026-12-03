<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * Where a mail's parts come from: the metadata list of the mail and every
 * part inside it, and a zip of the parts one level down.
 */
interface MailPartsSource
{
    public function isEnabled(): bool;

    /**
     * @return list<array<string, mixed>>|null the mail first, then every part; null when unreadable
     */
    public function readParts(string $absolutePath, string $contentType): ?array;

    /**
     * @return string|null path of a temporary zip ('' when there are no parts); null on failure
     */
    public function unpackToFile(string $absolutePath, string $contentType): ?string;
}
