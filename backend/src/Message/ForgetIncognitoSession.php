<?php

declare(strict_types=1);

namespace App\Message;

/**
 * A closing tab asked to forget its incognito session. Sent with a delay, so
 * a reload of the same tab can call it back ({@see \App\Service\Chat\Incognito\IncognitoSessions::markLeaving()}).
 *
 * Queued in: async_index (short hop, no AI call).
 */
final readonly class ForgetIncognitoSession
{
    public function __construct(
        public int $userId,
        public string $session,
        public string $token,
    ) {
    }
}
