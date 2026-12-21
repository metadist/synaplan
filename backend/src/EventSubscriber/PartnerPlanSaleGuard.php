<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Service\Iam\Partner\PartnerManagesPlanException;
use App\Service\Iam\Partner\PartnerPaidPlan;
use App\Service\Iam\Partner\PartnerPlanManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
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
final readonly class PartnerPlanSaleGuard
{
    public const CODE = 'MANAGED_BY_PARTNER';

    /**
     * Subscription checkout on the web. A store purchase is refused after
     * its receipt is verified ({@see PartnerPaidPlan::refuseNewStorePlan()}),
     * because only the receipt says whether it is the subscription the
     * account already holds.
     */
    public const PLAN_SALE_ROUTES = ['subscription_checkout'];

    public function __construct(
        private Security $security,
        private PartnerPaidPlan $plans,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !\in_array($event->getRequest()->attributes->get('_route'), self::PLAN_SALE_ROUTES, true)) {
            return;
        }
        $user = $this->security->getUser();
        $manager = $user instanceof User ? $this->plans->managerOf($user) : null;
        if (null !== $manager) {
            $event->setResponse(self::refusal($manager));
        }
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION)]
    public function onException(ExceptionEvent $event): void
    {
        $refused = $event->getThrowable();
        if ($refused instanceof PartnerManagesPlanException) {
            $event->setResponse(self::refusal($refused->manager));
        }
    }

    private static function refusal(PartnerPlanManager $manager): JsonResponse
    {
        return new JsonResponse([
            'error' => sprintf('%s manages the plan of this account.', $manager->name),
            'code' => self::CODE,
            'partner' => $manager->name,
            'accountUrl' => $manager->accountUrl,
        ], Response::HTTP_CONFLICT);
    }
}
