<?php

declare(strict_types=1);

namespace App\Service\Api;

/**
 * A known request field holds a value the API does not accept.
 */
final class InvalidRequestField extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $param,
        string $message,
    ) {
        parent::__construct($message);
    }
}
