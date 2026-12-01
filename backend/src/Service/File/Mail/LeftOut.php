<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * A part of a mail that is not stored, with the reason the mail's text names.
 */
final readonly class LeftOut
{
    public const INLINE_PICTURE = 'a picture inside the text, under 10 KB';
    public const SIGNATURE = 'a signature';
    public const TOO_DEEP = 'a mail nested more than %d deep';
    public const TOO_MANY = 'more than %d attachments';
    public const TREE_FULL = 'more than %d files from one mail';
    public const OUTLOOK_NESTED = 'inside an Outlook mail in a mail; Tika does not hand it out';
    public const NOT_HANDED_OUT = 'Tika did not hand it out';
    public const TYPE_REFUSED = 'file type not accepted';
    public const TOO_LARGE = 'too large';
    public const NOT_STORED = 'not stored: %s';

    public function __construct(
        public string $name,
        public string $reason,
    ) {
    }
}
