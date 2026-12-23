<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Service\Billing\Reload\ReloadInvoiceHandler;
use App\Service\Billing\StripeWebhookRouter;
use App\Service\Referral\ReferralTracker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\StripeObject;

final class StripeWebhookRouterTest extends TestCase
{
    public function testOnlyAPaidInvoiceReachesTheReferralAttribution(): void
    {
        $invoice = StripeObject::constructFrom(['id' => 'in_1', 'customer' => 'cus_1']);
        $referrals = $this->createMock(ReferralTracker::class);
        $referrals->expects($this->once())->method('invoicePaidByCustomer')->with($invoice);
        $router = new StripeWebhookRouter($this->createStub(ReloadInvoiceHandler::class), $referrals, new NullLogger());

        $router->afterHandled('invoice.payment_succeeded', $invoice);
        $router->afterHandled('invoice.payment_failed', $invoice);
        $router->afterHandled('customer.subscription.updated', $invoice);
        $router->afterHandled('invoice.payment_succeeded', 'not an object');
    }

    public function testAnObjectOfAnotherAppIsTakenAndNeverHandled(): void
    {
        $reloads = $this->createMock(ReloadInvoiceHandler::class);
        $reloads->expects($this->never())->method('handle');
        $referrals = $this->createMock(ReferralTracker::class);
        $referrals->expects($this->never())->method('invoicePaidByCustomer');
        $router = new StripeWebhookRouter($reloads, $referrals, new NullLogger());

        $session = StripeObject::constructFrom(['id' => 'cs_1', 'metadata' => ['source' => 'sismass']]);
        $invoice = StripeObject::constructFrom([
            'id' => 'in_2',
            'customer' => 'cus_2',
            'metadata' => ['type' => 'reload'],
            'subscription_details' => ['metadata' => ['source' => 'sismass']],
        ]);

        $this->assertTrue($router->route('checkout.session.completed', $session));
        $this->assertTrue($router->route('invoice.payment_succeeded', $invoice));
        $router->afterHandled('invoice.payment_succeeded', $invoice);
    }

    public function testSynaplansOwnObjectIsLeftToTheController(): void
    {
        $router = new StripeWebhookRouter($this->createStub(ReloadInvoiceHandler::class), $this->createStub(ReferralTracker::class), new NullLogger());

        $this->assertNull($router->route('checkout.session.completed', StripeObject::constructFrom(['id' => 'cs_2', 'metadata' => ['user_id' => '7', 'plan' => 'PRO']])));
    }
}
