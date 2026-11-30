<?php

declare(strict_types=1);

namespace App\Service\Guard;

/**
 * A way strangers reach the assistant without an account. Each channel has
 * its own switch and its own time budget for the injection check: a mail
 * answer may take a while, a chat message should not wait long.
 */
enum GuardChannel: string
{
    case Email = 'EMAIL';
    case WhatsApp = 'WHATSAPP';

    /**
     * Seconds the check may take before the message goes through unchecked.
     */
    public function timeoutSeconds(): int
    {
        return match ($this) {
            self::Email => 20,
            self::WhatsApp => 10,
        };
    }

    /**
     * BCONFIG setting in group GUARD that switches the check for this channel.
     */
    public function enabledSetting(): string
    {
        return $this->value.'_ENABLED';
    }
}
