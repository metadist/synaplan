<?php

declare(strict_types=1);

namespace App\Service\File\Mail;

/**
 * Set on the upload of a mail's attachment: how deep it sits below the
 * uploaded mail, and the file count the whole mail has left.
 */
final readonly class MailLineage
{
    public function __construct(
        public int $depth,
        public MailBudget $budget,
    ) {
    }
}
