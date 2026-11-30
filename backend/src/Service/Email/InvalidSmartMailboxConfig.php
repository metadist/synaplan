<?php

declare(strict_types=1);

namespace App\Service\Email;

/**
 * A smart-mailbox setting is set but cannot be used. The message names the
 * setting and what it expects; it never repeats the value.
 */
final class InvalidSmartMailboxConfig extends \InvalidArgumentException
{
    public static function forKey(string $key, string $expected): self
    {
        return new self(sprintf('%s is invalid: expected %s.', $key, $expected));
    }
}
