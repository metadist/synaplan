<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Entity\User;
use App\Model\ReloadStatus;
use App\Repository\BillingReloadRepository;
use App\Repository\UserRepository;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\RateLimitService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reloads a budget that runs low, for an account that agreed to it.
 *
 * {@see \App\MessageHandler\CheckAutoReloadHandler} asks after every usage
 * row of such an account. One reload is started, through
 * {@see ReloadCharger::automatic()}, only when all of this holds:
 *
 * - the operator's switch is on and a used-up budget stops a turn on this
 *   install ({@see ReloadLimits::autoReloadOn()}, {@see PremiumFeatureGate});
 * - a running Stripe subscription pays for the account, the person
 *   switched the automatic reload on under it, and chose an amount
 *   ({@see ReloadSettings::of()});
 * - the plan has a budget, and what is left of it is at or under the
 *   trigger ({@see ReloadLimits::triggerEur()});
 * - no reload of the account is open;
 * - the billing month has not had its count of automatic reloads
 *   ({@see ReloadLimits::maxPerPeriod()});
 * - the automatic reload before did not end in a way that makes another
 *   one wrong ({@see mayFollow()}).
 *
 * Two checks at the same moment start one reload: the second finds the
 * account's open slot taken. A card that is declined, and a bank that asks
 * the person, leave the reload open, so nothing is tried again until the
 * person acts; they are told by mail, because nobody was at the screen.
 * A reload that became credit sends its receipt from {@see ReloadReceipt}.
 */
final readonly class AutoReload
{
    /**
     * How long after an automatic reload was given up the next one waits.
     * A reload is given up when the payment provider did not carry out a
     * call. Without the wait every usage row would knock on its door again.
     */
    public const RETRY_AFTER_SECONDS = 900;

    public function __construct(
        private UserRepository $users,
        private ReloadLimits $limits,
        private PremiumFeatureGate $gate,
        private ReloadSettings $settings,
        private RateLimitService $budgets,
        private BillingReloadRepository $reloads,
        private ReloadCharger $charger,
        private ReloadMailer $mailer,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Starts one automatic reload of the account when it is due. Returns
     * where that reload stands, or null when none was started.
     */
    public function check(int $userId): ?ReloadOutcome
    {
        // The operator's switch first: it is the one that stops every charge.
        if (!$this->limits->autoReloadOn() || !$this->gate->isCostBudgetEnforced()) {
            return null;
        }
        $user = $this->users->find($userId);
        if (!$user instanceof User) {
            return null;
        }
        $choice = $this->settings->of($user);
        if (!$choice->auto || null === $choice->amountEur || ReloadPayer::Stripe !== ReloadPayer::of($user)) {
            return null;
        }

        $budget = $this->budgets->checkCostBudget($user);
        // No reload entry: the plan has no limit, so there is nothing to reload.
        if (null === $budget['reload'] || (float) $budget['remaining'] > $this->limits->triggerEur()) {
            return null;
        }
        if (null !== $this->reloads->openFor($userId)) {
            return null;
        }
        // The month the person is shown their count for ({@see ReloadOverview}).
        [$monthStart, $monthEnd] = $this->budgets->getBillingPeriod($user);
        if ($this->reloads->countAutomaticInPeriod($userId, $monthStart, $monthEnd) >= $this->limits->maxPerPeriod()) {
            return null;
        }
        if (!$this->mayFollow($this->reloads->latestAutomaticFor($userId), $monthStart)) {
            return null;
        }

        try {
            $outcome = $this->charger->automatic($user, $choice->amountEur);
        } catch (ReloadRefused $e) {
            // Another check took the slot, or the provider did not carry it out: nothing was charged.
            $this->logger->warning('Automatic reload not carried out', ['user_id' => $userId, 'code' => $e->errorCode]);

            return null;
        }
        $this->logger->info('Automatic reload started', ['user_id' => $userId, 'reload_id' => $outcome->reloadId, 'state' => $outcome->state, 'amount_eur' => $outcome->amountEur]);
        $this->tellOfAnOpenEnd($user, $outcome);

        return $outcome;
    }

    /**
     * Whether another automatic reload may follow $last, the one the
     * account started before.
     *
     * Not within {@see RETRY_AFTER_SECONDS} of one that was given up. And
     * not in a billing month in which one was paid and gave no credit
     * ({@see ReloadCredit::NOT_CREDITED}): a person has to look at that
     * payment first, and a second charge would only repeat it.
     */
    private function mayFollow(?BillingReload $last, int $monthStart): bool
    {
        if (null === $last || ReloadStatus::Void !== $last->getStatus()) {
            return true;
        }
        if (ReloadCredit::NOT_CREDITED === $last->getErrorCode()) {
            return $last->getCreated() < $monthStart;
        }

        return $this->clock->now()->getTimestamp() - $last->getUpdated() >= self::RETRY_AFTER_SECONDS;
    }

    /**
     * Mails the person when the reload stays open because it could not be
     * charged: nobody saw it fail. A paid reload has its receipt, and one
     * that is still settling has nothing to say yet.
     */
    private function tellOfAnOpenEnd(User $user, ReloadOutcome $outcome): void
    {
        $waits = ReloadStatus::ActionRequired->value === $outcome->state;
        if (!$waits && ReloadStatus::Failed->value !== $outcome->state) {
            return;
        }
        $mail = trim((string) $user->getMail());
        if ('' !== $mail) {
            $this->mailer->couldNotReload($mail, $user->getLocale(), $outcome->amountEur, $waits);
        }
    }
}
