<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

use App\Entity\BillingReload;
use App\Entity\User;
use App\Model\ReloadStatus;
use App\Repository\BillingReloadRepository;
use App\Service\Billing\BillingService;
use Psr\Log\LoggerInterface;

/**
 * What the billing page shows next to a person's reload settings: the
 * reloads they had, the invoice of each, and the saved payment method.
 *
 * The history is read from BBILLING_RELOADS and makes no call to the
 * payment provider. The page of an invoice and the saved method are asked
 * of the provider when the person opens them, so neither is stored here and
 * a link is never an old one.
 *
 * Called by {@see \App\Controller\ReloadRecordsController}. Every method
 * acts on the account it is given and reads nothing of another one.
 */
final readonly class ReloadRecords
{
    /** How many reloads the history lists, newest first. */
    public const HISTORY_LENGTH = 24;

    public function __construct(
        private BillingReloadRepository $reloads,
        private ReloadChargeGateway $gateway,
        private BillingService $billing,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The last reloads of $user, newest first: the paid ones and the one
     * that is open. `amount_eur` of a paid reload is its credit, excluding
     * tax; of an open one it is what the reload was started with.
     *
     * @return list<array{id: int, created_at: int, paid_at: int|null, amount_eur: float, trigger: string, state: string, has_invoice: bool}>
     */
    public function history(User $user): array
    {
        return array_map(
            static fn (BillingReload $reload): array => [
                'id' => (int) $reload->getId(),
                'created_at' => $reload->getCreated(),
                'paid_at' => ReloadStatus::Paid === $reload->getStatus() ? $reload->getUpdated() : null,
                'amount_eur' => (float) $reload->getAmount(),
                'trigger' => $reload->getTrigger()->value,
                'state' => $reload->getStatus()->value,
                // A draft has no page yet; a finalized invoice has.
                'has_invoice' => null !== $reload->getStripeInvoiceId() && null !== $reload->getHostedUrl(),
            ],
            $this->reloads->recentFor((int) $user->getId(), self::HISTORY_LENGTH),
        );
    }

    /**
     * The page of the invoice of one reload of $user, as the payment
     * provider gives it now. When the provider does not answer, the page
     * stored with the reload is given instead.
     *
     * @throws ReloadRefused when the reload is not one of this account, has no invoice with a page, or the provider did not answer and no page is stored
     */
    public function invoiceUrl(User $user, int $reloadId): string
    {
        $reload = $this->reloads->byId($reloadId);
        $invoiceId = $reload?->getStripeInvoiceId();
        if (null === $reload || $reload->getUserId() !== (int) $user->getId() || null === $invoiceId) {
            throw ReloadRefused::noInvoice();
        }

        try {
            $url = $this->gateway->invoice($invoiceId)->hostedUrl ?? $reload->getHostedUrl();
        } catch (ReloadGatewayUnavailable $e) {
            if (ReloadGatewayUnavailable::NO_SUCH_INVOICE === $e->kind) {
                throw ReloadRefused::noInvoice();
            }
            $this->logger->warning('Reload invoice page: the provider did not answer; the stored page is used', ['user_id' => $user->getId(), 'reload_id' => $reloadId]);
            $url = $reload->getHostedUrl() ?? throw ReloadRefused::gatewayUnavailable();
        }

        return $url ?? throw ReloadRefused::noInvoice();
    }

    /**
     * The saved payment method a reload of $user charges. `card` is null
     * when there is none: no running Stripe subscription pays for the
     * account, or its method is neither a card nor Link. `known` is false
     * when the provider did not say, and the page then names no method.
     *
     * @return array{card: array{kind: string, brand: string|null, last4: string|null, exp_month: int|null, exp_year: int|null}|null, known: bool}
     */
    public function card(User $user): array
    {
        $customerId = $user->getStripeCustomerId();
        if (!$this->billing->isEnabled() || ReloadPayer::Stripe !== ReloadPayer::of($user) || !is_string($customerId) || '' === $customerId) {
            return ['card' => null, 'known' => true];
        }

        try {
            return ['card' => $this->gateway->savedCard($customerId, ReloadPayer::stripeSubscriptionId($user))?->toArray(), 'known' => true];
        } catch (ReloadGatewayUnavailable) {
            return ['card' => null, 'known' => false];
        }
    }
}
