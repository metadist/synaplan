<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Service\Billing\Reload\ReloadInvoice;
use App\Service\Billing\Reload\ReloadInvoiceHandler;
use Stripe\StripeObject;

/**
 * Decides which Stripe events are not the subscription handlers' business.
 *
 * {@see \App\Controller\StripeWebhookController} asks this class first,
 * with one call. An event it takes never reaches the handlers in the
 * controller. Today it takes the invoice events of a budget reload: an
 * invoice with `metadata.type = reload` goes to
 * {@see ReloadInvoiceHandler}. Every other event is left to the
 * controller, which handles it as before.
 */
final readonly class StripeWebhookRouter
{
    public function __construct(
        private ReloadInvoiceHandler $reloadInvoices,
    ) {
    }

    /**
     * Handles an event that belongs to a handler outside the controller.
     * Null when the event is not taken here. Otherwise whether the handler
     * acted on it, which is what the controller logs.
     */
    public function route(string $eventType, mixed $object): ?bool
    {
        if (!str_starts_with($eventType, 'invoice.') || !$object instanceof StripeObject || !ReloadInvoice::isReload($object)) {
            return null;
        }

        return $this->reloadInvoices->handle($eventType, $object);
    }
}
