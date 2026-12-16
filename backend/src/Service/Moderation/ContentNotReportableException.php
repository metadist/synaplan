<?php

declare(strict_types=1);

namespace App\Service\Moderation;

/**
 * The content does not exist, or the reporter cannot see it. Both answer the
 * same way, so a report never tells whether a private item exists.
 */
final class ContentNotReportableException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Content not found');
    }
}
