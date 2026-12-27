<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\User;
use App\Repository\UserRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stores what a person chooses for their reload on the plan page.
 *
 * Called by {@see \App\Controller\ReloadController::save()}. Writes `reload`
 * in BPAYMENTDETAILS, which {@see ReloadSettings} reads back, and no other
 * key of that column. The amount has to fit the operator's limits
 * ({@see ReloadLimits}). Switching the automatic reload on is the person's
 * consent to automatic charges: its time, its place, and the Stripe
 * subscription it is given under are stored with it. Switching it off
 * removes them, for every account, whoever bills it. So does a new amount
 * that is stored while the automatic reload does not apply: what comes back
 * after a failed payment is the amount the person agreed to, or nothing.
 * Who pays, and whether a consent may be given, is read from `subscription`
 * as the database holds it, under the same row lock as the change.
 *
 * Nothing is charged here. No Stripe call is made.
 */
final readonly class ReloadSettingsChange
{
    /** Where consent comes from when the person switches the automatic reload on themselves. */
    public const CONSENT_PLAN_PAGE = 'plan_page';

    /** The key of BPAYMENTDETAILS that holds the subscription the payer is read from. */
    private const SUBSCRIPTION_KEY = 'subscription';

    public function __construct(
        private ReloadSettings $settings,
        private ReloadLimits $limits,
        private UserRepository $users,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Stores the amount, the automatic switch, or both, and returns the
     * choice as it applies afterwards. Only what is sent changes; the rest
     * stays as the database holds it when the change is written. Nothing is
     * stored when any part is refused.
     *
     * @param mixed     $amountEur the amount as the request sent it; null leaves it as it is
     * @param bool|null $auto      null leaves the switch as it is
     *
     * @throws ReloadSettingsRejected with the code and the HTTP status of the refusal
     */
    public function apply(User $user, mixed $amountEur, ?bool $auto): ReloadChoice
    {
        if (null === $amountEur && null === $auto) {
            return $this->settings->of($user);
        }

        // The change is made to the choice as the database holds it, with the row locked, and
        // not to the copy this request loaded: saving an amount never brings back an automatic
        // reload or a consent that another request has switched off in the meantime. The payer
        // is read under the same lock, so a webhook that changed the subscription since this
        // request loaded the account decides what may be stored.
        $this->users->changePaymentDetail($user, ReloadSettings::KEY, function (mixed $stored) use ($user, $amountEur, $auto): array {
            $now = $this->withStoredSubscription($user, $this->users->lockedPaymentDetail((int) $user->getId(), self::SUBSCRIPTION_KEY));

            // A reload is a Stripe invoice: an account billed elsewhere has no settings for it.
            // It can still switch the automatic reload off, so a consent can always be taken back.
            if (ReloadPayer::Other === ReloadPayer::of($now) && (null !== $amountEur || true === $auto)) {
                throw new ReloadSettingsRejected('This plan is not billed through Stripe, so it cannot be reloaded here.', ReloadSettingsRejected::PAYER_NOT_STRIPE, Response::HTTP_CONFLICT);
            }

            $stored = is_array($stored) ? $stored : [];
            if (null !== $amountEur) {
                $accepted = $this->acceptedAmount($amountEur);
                // The person names this amount while the page shows them the automatic reload as
                // off. It is not an amount they agreed to be charged without a click, so the
                // switch is stored the way they see it.
                if (null === $auto && $this->isOnButDoesNotApply($now, $stored)) {
                    $stored = $this->withAutoOff($user, $stored);
                }
                $stored['amount_eur'] = $accepted;
            }
            if (null !== $auto) {
                $stored = $auto ? $this->withAutoOn($now, $stored) : $this->withAutoOff($user, $stored);
            }

            return $stored;
        });

        return $this->settings->of($user);
    }

    /**
     * Whether the automatic reload is stored as on and does not apply now:
     * the payment of the subscription failed or is not settled, the
     * subscription is another one than the consent was given under, or the
     * amount agreed to is under the operator's minimum. {@see ReloadSettings::of()}
     * reads the same three conditions and reports `auto` as false then.
     *
     * @param array<string, mixed> $stored
     */
    private function isOnButDoesNotApply(User $user, array $stored): bool
    {
        return true === ($stored['auto'] ?? false)
            && !(ReloadSettings::consentCounts($user, $stored) && $this->limits->mayChargeWithoutAClick($stored['amount_eur'] ?? null));
    }

    /**
     * A copy of $user that holds $subscription, the subscription as the
     * database holds it now, for the checks of this change. The account
     * itself is left as it was loaded; the write brings it in step.
     */
    private function withStoredSubscription(User $user, mixed $subscription): User
    {
        $details = $user->getPaymentDetails();
        if (is_array($subscription)) {
            $details[self::SUBSCRIPTION_KEY] = $subscription;
        } else {
            unset($details[self::SUBSCRIPTION_KEY]);
        }
        $now = clone $user;
        $now->setPaymentDetails($details);

        return $now;
    }

    /**
     * The amount in whole euros, when it is a whole number inside the
     * operator's limits.
     *
     * @throws ReloadSettingsRejected
     */
    private function acceptedAmount(mixed $amountEur): int
    {
        [$min, $max] = $this->limits->range();
        if (!is_int($amountEur) && !is_float($amountEur)) {
            throw new ReloadSettingsRejected('The reload amount must be a whole number of euros.', ReloadSettingsRejected::AMOUNT_INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($amountEur < $min) {
            throw $this->tooLow($min);
        }
        if ($amountEur > $max || floor($amountEur) !== (float) $amountEur) {
            throw new ReloadSettingsRejected(sprintf('The reload amount must be a whole number of euros, up to %d.', $max), ReloadSettingsRejected::AMOUNT_INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return (int) $amountEur;
    }

    /**
     * The stored choice with the automatic reload switched on. That needs a
     * running Stripe subscription whose payment is settled and did not fail
     * ({@see ReloadPayer::automaticSubscriptionId()}) and an amount the
     * person has seen, and it records their consent for that subscription.
     *
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     *
     * @throws ReloadSettingsRejected
     */
    private function withAutoOn(User $user, array $stored): array
    {
        // Only a card saved with a running, paid Stripe subscription can be charged without a click.
        $subscriptionId = ReloadPayer::automaticSubscriptionId($user);
        if (null === $subscriptionId) {
            throw new ReloadSettingsRejected('An automatic reload needs a saved card. Without one the budget can be reloaded by hand.', ReloadSettingsRejected::NEEDS_SAVED_CARD, Response::HTTP_CONFLICT);
        }

        // What is charged without a click is an amount the person agreed to. Someone who
        // chose none agrees to the default they are shown now, so that is stored as theirs.
        // A level without a default shows none: there the person names an amount first.
        $chosen = $stored['amount_eur'] ?? null;
        if (!is_int($chosen)) {
            $stored['amount_eur'] = $this->limits->defaultEurFor($user->getRateLimitLevel())
                ?? throw new ReloadSettingsRejected('This plan has no default reload amount. Choose an amount first.', ReloadSettingsRejected::AMOUNT_NOT_SET, Response::HTTP_CONFLICT);
        } elseif (!$this->limits->mayChargeWithoutAClick($chosen)) {
            throw $this->tooLow($this->limits->range()[0]);
        }

        // A consent that counts for this subscription stands; a new one gets its own time and place.
        if (!ReloadSettings::consentCounts($user, $stored)) {
            $stored['consent_at'] = $this->clock->now()->getTimestamp();
            $stored['consent_source'] = self::CONSENT_PLAN_PAGE;
            $stored['consent_subscription_id'] = $subscriptionId;
            $this->logger->info('Automatic reload switched on', ['user_id' => $user->getId(), 'consent_source' => self::CONSENT_PLAN_PAGE]);
        }
        $stored['auto'] = true;

        return $stored;
    }

    /**
     * The stored choice with the automatic reload switched off and the
     * consent removed.
     *
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    private function withAutoOff(User $user, array $stored): array
    {
        unset($stored['consent_at'], $stored['consent_source'], $stored['consent_subscription_id']);
        $stored['auto'] = false;
        $this->logger->info('Automatic reload switched off', ['user_id' => $user->getId()]);

        return $stored;
    }

    private function tooLow(int $min): ReloadSettingsRejected
    {
        return new ReloadSettingsRejected(sprintf('The reload amount must be at least %d euros.', $min), ReloadSettingsRejected::AMOUNT_TOO_LOW, Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
