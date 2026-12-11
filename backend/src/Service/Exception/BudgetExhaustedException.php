<?php

declare(strict_types=1);

namespace App\Service\Exception;

/**
 * The account's cost budget is used up, so no paid call may start.
 */
final class BudgetExhaustedException extends \RuntimeException
{
    public const MESSAGE = 'The monthly usage budget of this account is used up.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE, 429);
    }
}
