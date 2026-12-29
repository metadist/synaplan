<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;
use App\Model\ReloadTrigger;
use App\Repository\BillingReloadRepository;
use App\Repository\UserRepository;
use App\Service\Billing\BillingMonth;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Sends the receipt of a reload that became credit: one mail to the
 * person, in their language, and one line to the operator inbox.
 *
 * It hears {@see ReloadCredited}, which {@see ReloadCredit} says once per
 * reload, so a reload has one receipt however its payment was learned of.
 * The receipt of an automatic reload also says which one of the billing
 * month it was, so the last one the cap allows is announced with it.
 *
 * Runs inside the call that wrote the credit. Nothing here can undo that:
 * {@see ReloadCredit} catches what this throws, and {@see ReloadMailer}
 * logs a mail that cannot be sent.
 */
final readonly class ReloadReceipt
{
    public function __construct(
        private BillingReloadRepository $reloads,
        private UserRepository $users,
        private ReloadSettings $settings,
        private BillingMonth $billingMonth,
        private ReloadMailer $mailer,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onCredited(ReloadCredited $event): void
    {
        $reload = $this->reloads->byId($event->reloadId);
        $user = $this->users->find($event->userId);
        if (null === $reload || !$user instanceof User || $reload->getUserId() !== $event->userId) {
            $this->logger->warning('Reload receipt: the reload or its account is gone', ['user_id' => $event->userId, 'reload_id' => $event->reloadId]);

            return;
        }

        $credit = (float) $reload->getAmount();
        $automatic = ReloadTrigger::Auto === $reload->getTrigger();
        $mail = trim((string) $user->getMail());
        if ('' !== $mail) {
            $choice = $this->settings->of($user);
            $this->mailer->reloaded($mail, $user->getLocale(), $credit, $reload->getHostedUrl(), $automatic ? $this->countOf($user, $reload->getCreated(), $choice->maxPerPeriod) : null, $choice->triggerEur);
        }
        $this->mailer->tellOperator($event->userId, $mail, $credit, $automatic, $reload->getStripeInvoiceId());
    }

    /**
     * Which automatic reload of its billing month this one was, and how
     * many a month allows this account ($maxPerPeriod).
     *
     * @return array{0: int, 1: int}
     */
    private function countOf(User $user, int $startedAt, int $maxPerPeriod): array
    {
        [$from, $to] = $this->billingMonth->containing($user, $startedAt);

        return [
            max(1, $this->reloads->countAutomaticInPeriod((int) $user->getId(), $from, $to)),
            $maxPerPeriod,
        ];
    }
}
