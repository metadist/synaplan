<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * The owner already has as many active keys as one account may hold.
 */
final class ApiKeyLimitReachedException extends \RuntimeException
{
    public function __construct(public readonly int $limit)
    {
        parent::__construct(sprintf('You can have at most %d active API keys. Deactivate or delete one first.', $limit));
    }
}
