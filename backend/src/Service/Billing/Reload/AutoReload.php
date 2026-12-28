<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Entity\User;
use App\Model\ReloadStatus;
use App\Model\ReloadTrigger;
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
 * row of such an account, and once when the person switches the automatic
 * reload on; {@see AutoReloadSweep} asks every minute. One reload is started, through
 * {@see ReloadCharger::automatic()}, only when all of this holds:
 *
 * - the operator's switch is on and a used-up budget stops a turn on this
 *   install ({@see ReloadLimits::autoReloadOn()}, {@see PremiumFeatureGate});
 * - the account is active ({@see User::isActive()}): one that is suspended,
 *   banned or has not paid its plan yet is never charged without a click;
 * - a running Stripe subscription pays for the account, the person
 *   switched the automatic reload on under it, and chose an amount
 *   ({@see ReloadSettings::of()});
 * - no reload of the account is open;
 * - the billing month has not had the count of automatic reloads the
 *   person chose ({@see ReloadChoice::$maxPerPeriod}, never above
 *   {@see ReloadLimits::maxPerPeriod()}), and not {@see GIVEN_UP_PER_PERIOD}
 *   attempts that ended without a charge;
 * - the automatic reload before did not end in a way that makes another
 *   one wrong ({@see mayFollow()});
 * - the plan has a budget, and what is left of it is at or under the
 *   line the person chose ({@see ReloadChoice::$triggerEur}, the operator's
 *   {@see ReloadLimits::triggerEur()} until they choose). The budget is read last,
 *   so a reload that was credited a moment ago is in it.
 *
 * Two checks at the same moment start one reload: the handler runs one
 * check per account at a time, and the account has one open slot. A card
 * that is declined, a bank that asks the person, and a charge the payment
 * provider did not answer leave the reload open, so nothing is tried again
 * until the person acts; they are told by mail, because nobody was at the
 * screen. A reload the provider did not carry out before the charge is
 * given up and asked for again after {@see RETRY_AFTER_SECONDS}; the last
 * such attempt of a billing month tells the person. A reload that became
 * credit sends its receipt from {@see ReloadReceipt}.
 */
final readonly class AutoReload
{
    /** The lock one check of an account holds, so two checks never charge the same account at once. */
    public const LOCK_PREFIX = 'auto-reload-';

    /** How long that lock lasts at most: longer than one check can take, with at most five calls to the payment provider. */
    public const LOCK_SECONDS = 300;

    /**
     * How long after an automatic reload was given up the next one waits.
     * A reload is given up when the payment provider did not carry out a
     * call. Without the wait every usage row would knock on its door again.
     */
    public const RETRY_AFTER_SECONDS = 900;

    /**
     * How many automatic reloads of one billing month may end without a
     * charge before the month has no further attempt. An error that does
     * not pass, such as a customer the provider cannot place for the tax,
     * would otherwise make a draft invoice every quarter of an hour.
     */
    public const GIVEN_UP_PER_PERIOD = 3;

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
        return $this->attempt($userId)->outcome;
    }

    /**
     * Starts one automatic reload of the account when it is due, and says
     * whether the check is worth asking again.
     */
    public function attempt(int $userId): AutoReloadCheck
    {
        $nothing = new AutoReloadCheck();
        // The operator's switch first: it is the one that stops every charge.
        if (!$this->limits->autoReloadOn() || !$this->gate->isCostBudgetEnforced()) {
            return $nothing;
        }
        $user = $this->users->find($userId);
        // A suspended or banned account cannot sign in to switch its reload off, and the
        // sweep asks without any use of the product: its card is left alone.
        if (!$user instanceof User || !$user->isActive()) {
            return $nothing;
        }
        $choice = $this->settings->of($user);
        if (!$choice->auto || null === $choice->amountEur || ReloadPayer::Stripe !== ReloadPayer::of($user)) {
            return $nothing;
        }
        if (null !== $this->reloads->openFor($userId)) {
            return $nothing;
        }
        // The month the person is shown their count for ({@see ReloadOverview}).
        [$monthStart, $monthEnd] = $this->budgets->getBillingPeriod($user);
        if ($this->reloads->countAutomaticInPeriod($userId, $monthStart, $monthEnd) >= $choice->maxPerPeriod) {
            return $nothing;
        }
        $givenUp = $this->reloads->countGivenUpAutomaticInPeriod($userId, $monthStart, $monthEnd);
        if ($givenUp >= self::GIVEN_UP_PER_PERIOD || !$this->mayFollow($this->reloads->latestAutomaticFor($userId), $monthStart)) {
            return $nothing;
        }

        $budget = $this->budgets->checkCostBudget($user);
        // No reload entry: the plan has no limit, so there is nothing to reload. A reload
        // that was opened since the slot was read is in the same answer as the budget.
        if (null === $budget['reload'] || ReloadStatus::NO_RELOAD !== $budget['reload']['state'] || (float) $budget['remaining'] > $choice->triggerEur) {
            return $nothing;
        }

        try {
            $outcome = $this->charger->automatic($user, $choice->amountEur);
        } catch (ReloadRefused $e) {
            $this->logger->warning('Automatic reload not carried out', ['user_id' => $userId, 'code' => $e->errorCode]);

            return $this->afterRefusal($user, $choice->amountEur, $e, $givenUp);
        }
        $this->logger->info('Automatic reload started', ['user_id' => $userId, 'reload_id' => $outcome->reloadId, 'state' => $outcome->state, 'amount_eur' => $outcome->amountEur]);
        $this->tellOfAnOpenEnd($user, $outcome);

        return new AutoReloadCheck($outcome);
    }

    /**
     * What follows a reload the payment provider did not carry out.
     *
     * A reload that is still open got no answer to its charge: whether the
     * card was charged is not known here, so nothing more is done without
     * the person, and they are told. One that was given up before the
     * charge cost nothing: it is asked for again after the wait, and the
     * last attempt of the billing month tells the person instead. Another
     * check that took the open slot needs nothing.
     *
     * @param int $givenUp the attempts of this billing month that ended without a charge before this one
     */
    private function afterRefusal(User $user, int $amountEur, ReloadRefused $refusal, int $givenUp): AutoReloadCheck
    {
        if (ReloadRefused::ALREADY_OPEN === $refusal->errorCode) {
            return new AutoReloadCheck();
        }
        $left = $this->reloads->openFor((int) $user->getId());
        if (null !== $left) {
            if (ReloadTrigger::Auto === $left->getTrigger() && ReloadStatus::Pending === $left->getStatus()) {
                $this->tell($user, $amountEur, ReloadMailer::UNANSWERED);
            }

            return new AutoReloadCheck();
        }
        if ($givenUp + 1 >= self::GIVEN_UP_PER_PERIOD) {
            $this->tell($user, $amountEur, ReloadMailer::STOPPED);

            return new AutoReloadCheck();
        }

        return new AutoReloadCheck(retryInSeconds: self::RETRY_AFTER_SECONDS);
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
        if (ReloadStatus::ActionRequired->value === $outcome->state) {
            $this->tell($user, $outcome->amountEur, ReloadMailer::NEEDS_THE_PERSON);
        } elseif (ReloadStatus::Failed->value === $outcome->state) {
            $this->tell($user, $outcome->amountEur, ReloadMailer::DECLINED);
        }
    }

    private function tell(User $user, int $amountEur, string $reason): void
    {
        $mail = trim((string) $user->getMail());
        if ('' !== $mail) {
            $this->mailer->couldNotReload($mail, $user->getLocale(), $amountEur, $reason);
        }
    }
}
