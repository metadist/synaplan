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
 * in BPAYMENTDETAILS, which {@see ReloadSettings} reads back. The amount has
 * to fit the operator's limits ({@see ReloadLimits}). Switching the automatic
 * reload on is the person's consent to automatic charges: the time and the
 * place are stored with it, and switching it off removes them.
 *
 * Nothing is charged here. No Stripe call is made.
 */
final readonly class ReloadSettingsChange
{
    /** Where consent comes from when the person switches the automatic reload on themselves. */
    public const CONSENT_PLAN_PAGE = 'plan_page';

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
     * choice as it applies afterwards. Nothing is stored when any part is
     * refused.
     *
     * @param mixed     $amountEur the amount as the request sent it; null leaves it as it is
     * @param bool|null $auto      null leaves the switch as it is
     *
     * @throws ReloadSettingsRejected with the code and the HTTP status of the refusal
     */
    public function apply(User $user, mixed $amountEur, ?bool $auto): ReloadChoice
    {
        // A reload is a Stripe invoice: an account billed elsewhere has no settings for it.
        $payer = ReloadPayer::of($user);
        if (ReloadPayer::Other === $payer) {
            throw new ReloadSettingsRejected('This plan is not billed through Stripe, so it cannot be reloaded here.', ReloadSettingsRejected::PAYER_NOT_STRIPE, Response::HTTP_CONFLICT);
        }

        $details = $user->getPaymentDetails();
        $stored = $details[ReloadSettings::KEY] ?? null;
        $stored = is_array($stored) ? $stored : [];

        if (null !== $amountEur) {
            $stored['amount_eur'] = $this->acceptedAmount($amountEur);
        }
        if (null !== $auto) {
            $stored = $this->withAuto($user, $stored, $auto, $payer);
        }

        $details[ReloadSettings::KEY] = $stored;
        $user->setPaymentDetails($details);
        $this->users->save($user);

        return $this->settings->of($user);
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
            throw new ReloadSettingsRejected(sprintf('The reload amount must be at least %d euros.', $min), ReloadSettingsRejected::AMOUNT_TOO_LOW, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($amountEur > $max || floor($amountEur) !== (float) $amountEur) {
            throw new ReloadSettingsRejected(sprintf('The reload amount must be a whole number of euros, up to %d.', $max), ReloadSettingsRejected::AMOUNT_INVALID, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return (int) $amountEur;
    }

    /**
     * The stored choice with the automatic switch set. On needs a Stripe
     * payer and records the consent; off removes it.
     *
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     *
     * @throws ReloadSettingsRejected
     */
    private function withAuto(User $user, array $stored, bool $auto, ReloadPayer $payer): array
    {
        if (!$auto) {
            unset($stored['consent_at'], $stored['consent_source']);
            $stored['auto'] = false;
            $this->logger->info('Automatic reload switched off', ['user_id' => $user->getId()]);

            return $stored;
        }

        // Only a card saved with a Stripe subscription can be charged without a click.
        if (ReloadPayer::Stripe !== $payer) {
            throw new ReloadSettingsRejected('An automatic reload needs a saved card. Without one the budget can be reloaded by hand.', ReloadSettingsRejected::NEEDS_SAVED_CARD, Response::HTTP_CONFLICT);
        }

        // An earlier consent stands; only a new one gets a new time and place.
        if (!$this->settings->of($user)->auto) {
            $stored['consent_at'] = $this->clock->now()->getTimestamp();
            $stored['consent_source'] = self::CONSENT_PLAN_PAGE;
            $this->logger->info('Automatic reload switched on', ['user_id' => $user->getId(), 'consent_source' => self::CONSENT_PLAN_PAGE]);
        }
        $stored['auto'] = true;

        return $stored;
    }
}
