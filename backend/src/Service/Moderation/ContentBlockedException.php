<?php

declare(strict_types=1);

namespace App\Service\Moderation;

/**
 * The content was removed from sharing after a report: it cannot be shared
 * or published again until an operator lifts the block.
 */
final class ContentBlockedException extends \RuntimeException
{
    /** Machine-readable error code the API answers with. */
    public const CODE = 'content_blocked';

    // ShareController answers 422 for a message that says "cannot be shared";
    // these say "can't" so a block stays a 403 with its own code.
    public const CHAT_MESSAGE = "This chat was removed from sharing after a content report. It can't be shared again. Contact support if you think this is a mistake.";
    public const FILE_MESSAGE = "This file was removed from sharing after a content report. It can't get a public link again. Contact support if you think this is a mistake.";

    public static function chat(): self
    {
        return new self(self::CHAT_MESSAGE);
    }

    public static function file(): self
    {
        return new self(self::FILE_MESSAGE);
    }
}
