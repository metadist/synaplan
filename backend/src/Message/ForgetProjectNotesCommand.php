<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Take what a deleted or corrected note said out of a project's brief. It
 * is sent once per change; the worker acts only on the message of the
 * newest one, which covers the others. Carries ids only.
 */
final readonly class ForgetProjectNotesCommand
{
    public function __construct(
        public int $projectId,
        public int $userId,
        /** The row of `BPROJECTITEMLOG` this message stands for. */
        public int $logId,
    ) {
    }
}
