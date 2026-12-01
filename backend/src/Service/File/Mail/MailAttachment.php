<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * One part of a mail to store as a file of its own. The bytes wait in a
 * temporary file that {@see ParsedMail::discard()} removes.
 */
final readonly class MailAttachment
{
    public function __construct(
        public string $name,
        public string $tempPath,
        public string $mime,
    ) {
    }
}
