<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * What a mail holds once read: its headers and text, the parts to store and
 * the parts left out. A mail that cannot be read carries one sentence why.
 */
final readonly class ParsedMail
{
    public const NO_TIKA = 'Mails are read by Tika, which is not set up on this server.';
    public const ENCRYPTED = 'This mail is encrypted, so it cannot be read.';
    public const UNREADABLE = 'This file could not be read as a mail.';

    /**
     * @param list<array{0: string, 1: string}> $headers     label and value, in order
     * @param list<MailAttachment>              $attachments
     * @param list<LeftOut>                     $leftOut
     */
    public function __construct(
        public ?string $failure,
        public array $headers = [],
        public string $body = '',
        public array $attachments = [],
        public array $leftOut = [],
    ) {
    }

    public static function failed(string $sentence): self
    {
        return new self($sentence);
    }

    /**
     * Remove the temporary files of the parts.
     */
    public function discard(): void
    {
        foreach ($this->attachments as $attachment) {
            if (is_file($attachment->tempPath)) {
                @unlink($attachment->tempPath);
            }
        }
    }
}
