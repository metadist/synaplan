<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Service\Billing\Reload\ReloadInvoiceHandler;
use App\Service\Billing\StripeWebhookRouter;
use App\Service\Referral\ReferralTracker;
use PHPUnit\Framework\TestCase;
use Stripe\StripeObject;

final class StripeWebhookRouterTest extends TestCase
{
    public function testOnlyAPaidInvoiceReachesTheReferralAttribution(): void
    {
        $invoice = StripeObject::constructFrom(['id' => 'in_1', 'customer' => 'cus_1']);
        $referrals = $this->createMock(ReferralTracker::class);
        $referrals->expects($this->once())->method('invoicePaidByCustomer')->with($invoice);
        $router = new StripeWebhookRouter($this->createStub(ReloadInvoiceHandler::class), $referrals);

        $router->afterHandled('invoice.payment_succeeded', $invoice);
        $router->afterHandled('invoice.payment_failed', $invoice);
        $router->afterHandled('customer.subscription.updated', $invoice);
        $router->afterHandled('invoice.payment_succeeded', 'not an object');
    }
}
