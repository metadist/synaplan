<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Model\ManagedAccount;
use App\Service\Iam\ManagedAccountGuard;
use App\Service\Iam\ManagedAccountNotConfirmedException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The HTTP side of `ManagedAccountGuard`: an unconfirmed change to a managed
 * account answers 409 `MANAGED_ACCOUNT`, and a confirmed one is audited once
 * its answer is a success.
 */
final readonly class ManagedAccountSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ManagedAccountGuard $guard,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => ['onException', 20],
            KernelEvents::RESPONSE => ['onResponse', 0],
        ];
    }

    public function onException(ExceptionEvent $event): void
    {
        $refusal = $event->getThrowable();
        if (!$refusal instanceof ManagedAccountNotConfirmedException) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'error' => $refusal->getMessage(),
            'code' => ManagedAccount::ERROR_CODE,
            'userId' => $refusal->userId,
        ], Response::HTTP_CONFLICT));
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->guard->recordAnswer($event->getRequest(), $event->getResponse());
    }
}
