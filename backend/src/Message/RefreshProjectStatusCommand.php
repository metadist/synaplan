<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Write the status of a project's board again. After one of its items
 * changed it is sent with a delay, once per change: the worker acts only on
 * the message of the project's newest change, so changes that follow each
 * other closely pay for one model call. When someone opens a project whose
 * status is of an earlier day it is sent at once, with `opened`. Carries
 * ids only.
 */
final readonly class RefreshProjectStatusCommand
{
    public function __construct(
        public int $projectId,
        /** Who made the change or opened the project: the call is counted to them. */
        public int $userId,
        /** The row of `BPROJECTITEMLOG` this message stands for. */
        public int $logId,
        /** Asked for by someone who opened the project, not by a change. */
        public bool $opened = false,
        /** The language of the page that asked; null leaves it to the status and the account. */
        public ?string $language = null,
    ) {
    }
}
