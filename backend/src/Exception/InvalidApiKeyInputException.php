<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * A key request with a name or scope list that cannot be stored. The message
 * is safe to show: it names the field and, for a scope, the value sent.
 */
final class InvalidApiKeyInputException extends \InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly string $param,
    ) {
        parent::__construct($message);
    }
}
