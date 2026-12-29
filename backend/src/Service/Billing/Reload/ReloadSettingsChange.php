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
 * key of that column. The amount, the budget left at which an automatic
 * reload starts, and the number of automatic reloads a billing month may
 * have, have to fit the operator's limits ({@see ReloadLimits}), and the
 * budget left has to be under the amount. Switching the automatic reload on is the person's
 * consent to automatic charges: its time, its place, and the Stripe
 * subscription it is given under are stored with it, and so is the number
 * of reloads a month they were shown. A change of those numbers while it is on
 * moves the time of the consent to the change. Switching it off removes the consent,
 * for every account, whoever bills it. So does a new amount, a new number
 * or a new budget left that is stored while the automatic reload does not
 * apply: what comes back after a failed payment is what the person agreed
 * to, or nothing.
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
     * Stores the amount, the automatic switch, the number of automatic
     * reloads a billing month may have, the budget left at which one
     * starts, or several of them, and returns the choice as it applies
     * afterwards. Only what is sent changes; the rest stays as the database
     * holds it when the change is written. Nothing is stored when any part
     * is refused.
     *
     * @param mixed     $amountEur    the amount as the request sent it; null leaves it as it is
     * @param bool|null $auto         null leaves the switch as it is
     * @param mixed     $maxPerPeriod the number of automatic reloads a billing month as the request sent it; null leaves it as it is
     * @param mixed     $triggerEur   the budget left at which an automatic reload starts as the request sent it; null leaves it as it is
     *
     * @throws ReloadSettingsRejected with the code and the HTTP status of the refusal
     */
    public function apply(User $user, mixed $amountEur, ?bool $auto, mixed $maxPerPeriod = null, mixed $triggerEur = null): ReloadChoice
    {
        if (null === $amountEur && null === $auto && null === $maxPerPeriod && null === $triggerEur) {
            return $this->settings->of($user);
        }

        // The change is made to the choice as the database holds it, with the row locked, and
        // not to the copy this request loaded: saving an amount never brings back an automatic
        // reload or a consent that another request has switched off in the meantime. The payer
        // is read under the same lock, so a webhook that changed the subscription since this
        // request loaded the account decides what may be stored.
        $this->users->changePaymentDetail($user, ReloadSettings::KEY, function (mixed $stored) use ($user, $amountEur, $auto, $maxPerPeriod, $triggerEur): array {
            $now = $this->withStoredSubscription($user, $this->users->lockedPaymentDetail((int) $user->getId(), self::SUBSCRIPTION_KEY));
            $names = null !== $amountEur || null !== $maxPerPeriod || null !== $triggerEur;

            // A reload is a Stripe invoice: an account billed elsewhere has no settings for it.
            // It can still switch the automatic reload off, so a consent can always be taken back.
            if (ReloadPayer::Other === ReloadPayer::of($now) && ($names || true === $auto)) {
                throw new ReloadSettingsRejected('This plan is not billed through Stripe, so it cannot be reloaded here.', ReloadSettingsRejected::PAYER_NOT_STRIPE, Response::HTTP_CONFLICT);
            }

            $stored = is_array($stored) ? $stored : [];
            $agreedBefore = $this->agreedRule($now, $stored);
            $amount = null === $amountEur ? null : $this->acceptedAmount($amountEur);
            $accepted = [
                'amount_eur' => $amount,
                ReloadSettings::MAX_PER_PERIOD => null === $maxPerPeriod ? null : $this->acceptedPerPeriod($maxPerPeriod),
                // Read against the amount as it applies after this change.
                ReloadSettings::TRIGGER => null === $triggerEur ? null : $this->acceptedTrigger($triggerEur, $this->limits->amountFor($now->getRateLimitLevel(), $amount ?? $stored['amount_eur'] ?? null)),
            ];
            // The person names an amount, a number of reloads or a budget left while the page
            // shows them the automatic reload as off. It is not what they agreed to be charged
            // without a click, so the switch is stored the way they see it.
            if ($names && null === $auto && $this->isOnButDoesNotApply($now, $stored)) {
                $stored = $this->withAutoOff($user, $stored);
            }
            $stored = array_merge($stored, array_filter($accepted, static fn (?int $value): bool => null !== $value));
            if (null !== $auto) {
                $stored = $auto ? $this->withAutoOn($now, $stored) : $this->withAutoOff($user, $stored);
            }

            return $this->withRenewedConsent($now, $stored, $agreedBefore);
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
     * The number of automatic reloads a billing month may have, when it is
     * a whole number from one to the operator's number.
     *
     * @throws ReloadSettingsRejected
     */
    private function acceptedPerPeriod(mixed $maxPerPeriod): int
    {
        $most = $this->limits->maxPerPeriod();
        if ($most < 1) {
            throw new ReloadSettingsRejected('This install starts no automatic reloads, so there is no number to choose.', ReloadSettingsRejected::PER_PERIOD_INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $whole = (is_int($maxPerPeriod) || is_float($maxPerPeriod)) && floor($maxPerPeriod) === (float) $maxPerPeriod;
        if (!$whole || $maxPerPeriod < 1 || $maxPerPeriod > $most) {
            throw new ReloadSettingsRejected(sprintf('The number of automatic reloads in one billing month must be a whole number from 1 to %d.', $most), ReloadSettingsRejected::PER_PERIOD_INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return (int) $maxPerPeriod;
    }

    /**
     * The budget left at which an automatic reload starts, when it is whole
     * euros from one up to one under the reload amount: a reload has to
     * lift the budget over the line that started it. An account without an
     * amount yet is read against the largest amount a person can choose.
     *
     * @throws ReloadSettingsRejected
     */
    private function acceptedTrigger(mixed $triggerEur, ?int $amountEur): int
    {
        $most = ($amountEur ?? $this->limits->range()[1]) - 1;
        $whole = (is_int($triggerEur) || is_float($triggerEur)) && floor($triggerEur) === (float) $triggerEur;
        if (!$whole || $triggerEur < 1 || $triggerEur > $most) {
            throw new ReloadSettingsRejected(sprintf('The budget left at which a reload starts must be a whole number of euros, at least 1 and less than the reload amount (at most %d).', $most), ReloadSettingsRejected::TRIGGER_INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return (int) $triggerEur;
    }

    /**
     * The stored choice with the automatic reload switched on. That needs a
     * running Stripe subscription whose payment is settled and did not fail
     * ({@see ReloadPayer::automaticSubscriptionId()}) and an amount the
     * person has seen, and it records their consent for that subscription,
     * with the number of reloads a billing month they were shown.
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
        } else {
            // An amount stored above today's maximum is shown, and charged, as the maximum.
            // That is the amount agreed to now, also after the operator raises the maximum.
            $stored['amount_eur'] = $this->limits->amountFor($user->getRateLimitLevel(), $chosen) ?? $chosen;
        }
        // The same holds for when and how often: the line and the number the person is shown
        // now are stored as theirs, so a value the operator changes later is not charged to
        // someone who never saw it. Where the operator allows no automatic reload at all,
        // the number stored is the least a person can choose.
        $line = $this->limits->triggerFor($stored[ReloadSettings::TRIGGER] ?? null, $this->limits->amountFor($user->getRateLimitLevel(), $stored['amount_eur']));
        $stored[ReloadSettings::TRIGGER] = floor($line) === $line ? (int) $line : $line;
        $stored[ReloadSettings::MAX_PER_PERIOD] = max(1, $this->limits->perPeriodFor($stored[ReloadSettings::MAX_PER_PERIOD] ?? null));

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
     * The rule a counting consent stands for in $stored: amount, budget
     * left and number of reloads a billing month. Null when the automatic
     * reload is off or its consent does not count.
     *
     * @param array<string, mixed> $stored
     *
     * @return array{mixed, mixed, mixed}|null
     */
    private function agreedRule(User $user, array $stored): ?array
    {
        if (true !== ($stored['auto'] ?? false) || !ReloadSettings::consentCounts($user, $stored)) {
            return null;
        }

        return [$stored['amount_eur'] ?? null, $stored[ReloadSettings::TRIGGER] ?? null, $stored[ReloadSettings::MAX_PER_PERIOD] ?? null];
    }

    /**
     * The stored choice with the time of the consent moved to now, when the
     * person changed the rule of an automatic reload that was on before:
     * they were asked again, so the record says when they agreed to the
     * numbers that are charged.
     *
     * @param array<string, mixed>            $stored
     * @param array{mixed, mixed, mixed}|null $agreedBefore the rule before this change, as {@see agreedRule()} read it
     *
     * @return array<string, mixed>
     */
    private function withRenewedConsent(User $user, array $stored, ?array $agreedBefore): array
    {
        $agreedNow = $this->agreedRule($user, $stored);
        if (null === $agreedBefore || null === $agreedNow || $agreedBefore === $agreedNow) {
            return $stored;
        }
        $stored['consent_at'] = $this->clock->now()->getTimestamp();
        $this->logger->info('Automatic reload changed', ['user_id' => $user->getId(), 'amount_eur' => $agreedNow[0], 'trigger_eur' => $agreedNow[1], 'max_per_period' => $agreedNow[2]]);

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
        // A page that shows the automatic reload as off says so with every number it stores.
        if (true === ($stored['auto'] ?? false)) {
            $this->logger->info('Automatic reload switched off', ['user_id' => $user->getId()]);
        }
        $stored['auto'] = false;

        return $stored;
    }

    private function tooLow(int $min): ReloadSettingsRejected
    {
        return new ReloadSettingsRejected(sprintf('The reload amount must be at least %d euros.', $min), ReloadSettingsRejected::AMOUNT_TOO_LOW, Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
