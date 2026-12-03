<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * A smart-mailbox setting is set but cannot be used. The message names the
 * setting and what it expects; it never repeats the value.
 *
 * A runtime error, not an \InvalidArgumentException: callers that catch the
 * latter for bad user input (an email keyword) must not report a broken
 * server setting as the user's mistake.
 */
final class InvalidSmartMailboxConfig extends \UnexpectedValueException
{
    public static function forKey(string $key, string $expected): self
    {
        return new self(sprintf('%s is invalid: expected %s.', $key, $expected));
    }
}
