<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

/**
 * A request named a model that the caller's group allow-list does not
 * contain. The public API routes answer 403, not 404, so the admin's choice
 * is visible to the caller. It is an invalid argument, not a runtime
 * failure: routes without their own mapping answer 400, never 500.
 */
final class ModelNotAllowedException extends \InvalidArgumentException
{
    public function __construct(public readonly string $model)
    {
        parent::__construct(sprintf(
            'The model `%s` is not allowed for this account. Ask an admin to add it to your group\'s allowed models.',
            $model,
        ));
    }
}
