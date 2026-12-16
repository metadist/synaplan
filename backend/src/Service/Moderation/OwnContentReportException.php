<?php

declare(strict_types=1);

namespace App\Service\Moderation;

/**
 * The reporter owns the shared content. An owner removes their own share
 * instead of reporting it.
 */
final class OwnContentReportException extends \InvalidArgumentException
{
    /** Machine-readable error code the API answers with. */
    public const CODE = 'own_content';

    public function __construct()
    {
        parent::__construct('You cannot report your own chat.');
    }
}
