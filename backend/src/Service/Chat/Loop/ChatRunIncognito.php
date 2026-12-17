<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

/**
 * The incognito side of a new run: the SHA-256 of the tab's incognito
 * session, which owns the run, and "Use saved memories and knowledge" as the
 * turn sent it ({@see ChatRunState::$savedContext}).
 */
final readonly class ChatRunIncognito
{
    public function __construct(
        public string $session,
        public bool $savedContext = false,
    ) {
    }
}
