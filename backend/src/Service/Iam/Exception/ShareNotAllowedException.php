<?php

declare(strict_types=1);

namespace App\Service\Iam\Exception;

final class ShareNotAllowedException extends \RuntimeException
{
    /**
     * @param string|null $errorCode a machine-readable reason the API answers with, when the refusal has one
     */
    public function __construct(string $message, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }
}
