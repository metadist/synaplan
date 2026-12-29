<?php

declare(strict_types=1);

namespace App\Service\Exception;

/**
 * The message somebody wants answered again is gone, or not one of their own.
 */
final class OriginalMessageNotFoundException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Message not found');
    }
}
