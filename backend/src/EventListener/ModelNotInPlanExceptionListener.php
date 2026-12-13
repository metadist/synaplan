<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Iam\Policy\ModelNotInPlanException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers 403 `model_not_in_plan` when a request names a model that the
 * seat of the account does not reach and the route has no answer of its
 * own for it.
 *
 * The routes that save a model for later use throw the refusal and do not
 * catch it: the prompt of a widget step, a default model, a routing model.
 * A route of the public API catches it before it gets here and answers in
 * the error shape of that API.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 20)]
final class ModelNotInPlanExceptionListener
{
    /**
     * Turns the refusal into the JSON answer of the app: the sentence under
     * `error`, the fixed code under `code`. Every other error passes by.
     */
    public function __invoke(ExceptionEvent $event): void
    {
        $refusal = $event->getThrowable();
        if (!$refusal instanceof ModelNotInPlanException) {
            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => $refusal->getMessage(), 'code' => $refusal->errorCode()],
            Response::HTTP_FORBIDDEN,
        ));
    }
}
