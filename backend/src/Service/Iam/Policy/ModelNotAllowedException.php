<?php

declare(strict_types=1);

namespace App\Service\Iam\Policy;

/**
 * A request named a model that the caller's group allow-list does not
 * contain. The public API routes answer 403, not 404, so the admin's choice
 * is visible to the caller. It is an invalid argument, not a runtime
 * failure: routes without their own mapping answer 400, never 500.
 *
 * {@see ModelNotInPlanException} is the same refusal for another reason,
 * so every `catch` of this class answers both with 403 and
 * {@see errorCode()} says which one it was.
 */
class ModelNotAllowedException extends \InvalidArgumentException
{
    /** The `code` of the 403 an OpenAI-style route answers. */
    public const CODE = 'model_not_allowed';

    /**
     * @param string|null $message the sentence the caller reads; null for the one about the allow-list
     */
    public function __construct(public readonly string $model, ?string $message = null)
    {
        parent::__construct($message ?? sprintf(
            'The model `%s` is not allowed for this account. Ask an admin to add it to your group\'s allowed models.',
            $model,
        ));
    }

    /** The machine-readable reason of the refusal, for the `code` of an error body. */
    public function errorCode(): string
    {
        return self::CODE;
    }
}
