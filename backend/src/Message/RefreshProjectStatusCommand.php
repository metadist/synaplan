<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Write the status of a project's board again after one of its items
 * changed. Sent with a delay, once per change: the worker acts only on the
 * message of the project's newest change, so changes that follow each other
 * closely pay for one model call. Carries ids only.
 */
final readonly class RefreshProjectStatusCommand
{
    public function __construct(
        public int $projectId,
        /** Who made the change: the call is counted to them. */
        public int $userId,
        /** The row of `BPROJECTITEMLOG` this message stands for. */
        public int $logId,
    ) {
    }
}
