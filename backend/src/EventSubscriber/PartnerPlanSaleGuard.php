<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Iam\Partner\PartnerPaidPlan;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * No plan is sold to an account whose sign-in partner pays for it: the
 * partner's contract names the plan. The routes that start a plan purchase
 * answer 409 `MANAGED_BY_PARTNER` with the partner's name and, when the
 * partner gave one, the address where the person manages their account.
 *
 * A token top-up, the customer portal and ending a subscription stay
 * open: the first is not a plan, and the others let a person end what
 * they bought before the partner started to pay.
 *
 * Runs after the firewall (priority 8), which names the account.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
final readonly class PartnerPlanSaleGuard
{
    public const CODE = 'MANAGED_BY_PARTNER';

    public const STORE_ROUTE = 'iap_verify';

    /** Subscription checkout on the web, and the purchase an app store reports. */
    public const PLAN_SALE_ROUTES = ['subscription_checkout', self::STORE_ROUTE];

    public function __construct(
        private Security $security,
        private PartnerPaidPlan $plans,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !\in_array($event->getRequest()->attributes->get('_route'), self::PLAN_SALE_ROUTES, true)) {
            return;
        }
        $user = $this->security->getUser();
        $manager = $user instanceof User ? $this->plans->managerOf($user) : null;
        if (null === $manager) {
            return;
        }

        // A store plan the account already holds keeps reporting through the
        // same route (restore, renewal): that is no new sale.
        if ($manager->storePlan && self::STORE_ROUTE === $event->getRequest()->attributes->get('_route')) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'error' => sprintf('%s manages the plan of this account.', $manager->name),
            'code' => self::CODE,
            'partner' => $manager->name,
            'accountUrl' => $manager->accountUrl,
        ], Response::HTTP_CONFLICT));
    }
}
