<?php

declare(strict_types=1);

namespace App\Service\Message;

use App\Entity\Message;
use App\Entity\MessageMeta;

/**
 * Says of an incoming message that its person typed the web addresses in it.
 *
 * An incoming row names who the turn runs for, not who wrote its text: that
 * can be a forwarded mail, what another program sent, an older message asked
 * again, or the end of an answer the model shall go on with. So a text counts
 * as typed only where it came in from the keyboard of the person, and the code
 * that stores such a message says so here. Forgotten, an address does not count.
 */
final class TypedAddresses
{
    public static function vouch(Message $message): void
    {
        if (self::in($message->getText())) {
            $message->setMeta(MessageMeta::KEY_TYPED_ADDRESSES, '1');

            return;
        }
        $message->removeMeta(MessageMeta::KEY_TYPED_ADDRESSES);
    }

    public static function vouchedFor(Message $message): bool
    {
        return null !== $message->getMeta(MessageMeta::KEY_TYPED_ADDRESSES);
    }

    /** Whether a text a person typed holds a web address at all. */
    public static function in(string $text): bool
    {
        return str_contains($text, '://');
    }
}
