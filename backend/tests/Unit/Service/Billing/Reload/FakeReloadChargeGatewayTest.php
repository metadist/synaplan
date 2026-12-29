<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

use App\Service\Billing\Reload\FakeReloadChargeGateway;
use App\Service\Billing\Reload\ReloadGatewayUnavailable;
use App\Service\Billing\Reload\ReloadInvoice;
use App\Service\Billing\Reload\ReloadPayment;
use PHPUnit\Framework\TestCase;

/**
 * The fake payment provider refuses the calls Stripe refuses. The money
 * tests stand on it, so a sequence that passes here must be one Stripe
 * would carry out: no line and no finalize for an invoice that is no draft,
 * no charge of one that is not open, nothing for a draft that was deleted.
 */
final class FakeReloadChargeGatewayTest extends TestCase
{
    private const KEY = 'reload-7-3';

    public function testADraftThatWasTakenBackIsGone(): void
    {
        $gateway = new FakeReloadChargeGateway();
        $draft = $this->draft($gateway);

        $gateway->discard($draft->id);

        self::assertTrue($this->refuses(fn (): ReloadInvoice => $gateway->invoice($draft->id)), 'Stripe deletes a draft');
        self::assertTrue($this->refuses(fn () => $gateway->addItem(['invoice' => $draft->id, 'amount' => 1000], self::KEY.'-item')));
        self::assertTrue($this->refuses(fn (): ReloadInvoice => $gateway->finalize($draft->id, self::KEY.'-finalize')));
        self::assertTrue($this->refuses(fn (): ReloadPayment => $gateway->pay($draft->id, [], self::KEY.'-pay')));
    }

    public function testAnInvoiceThatWasVoidedTakesNoLineIsNotOpenedAgainAndIsNotCharged(): void
    {
        $gateway = new FakeReloadChargeGateway();
        $open = $this->open($gateway);

        $gateway->discard($open->id);

        self::assertSame(ReloadInvoice::STATUS_VOID, $gateway->invoice($open->id)->status);
        self::assertTrue($this->refuses(fn () => $gateway->addItem(['invoice' => $open->id, 'amount' => 1000], self::KEY.'-item-2')));
        self::assertTrue($this->refuses(fn (): ReloadInvoice => $gateway->finalize($open->id, self::KEY.'-finalize-2')));
        self::assertTrue($this->refuses(fn (): ReloadPayment => $gateway->pay($open->id, [], self::KEY.'-pay')));
        self::assertSame(ReloadInvoice::STATUS_VOID, $gateway->invoice($open->id)->status, 'finalizing did not open it again');
    }

    public function testAnInvoiceOfACustomerWithoutAPlaceForTaxStaysADraft(): void
    {
        $gateway = new FakeReloadChargeGateway();
        $gateway->taxLocationMissing = true;
        $draft = $this->draft($gateway);
        $gateway->addItem(['invoice' => $draft->id, 'amount' => 1000], self::KEY.'-item');

        try {
            $gateway->finalize($draft->id, self::KEY.'-finalize');
            self::fail('The invoice was finalized.');
        } catch (ReloadGatewayUnavailable $refusal) {
            self::assertSame(ReloadGatewayUnavailable::TAX_LOCATION_MISSING, $refusal->kind);
        }

        self::assertSame(ReloadInvoice::STATUS_DRAFT, $gateway->invoice($draft->id)->status);
        self::assertTrue($this->refuses(fn (): ReloadPayment => $gateway->pay($draft->id, [], self::KEY.'-pay')), 'nothing to charge');
    }

    public function testADraftIsNotChargedAndAnOpenInvoiceTakesNoLine(): void
    {
        $gateway = new FakeReloadChargeGateway();
        $draft = $this->draft($gateway);

        self::assertTrue($this->refuses(fn (): ReloadPayment => $gateway->pay($draft->id, [], self::KEY.'-pay')), 'a draft has nothing to charge');

        $gateway->addItem(['invoice' => $draft->id, 'amount' => 1000], self::KEY.'-item');
        $gateway->finalize($draft->id, self::KEY.'-finalize');

        self::assertTrue($this->refuses(fn () => $gateway->addItem(['invoice' => $draft->id, 'amount' => 500], self::KEY.'-item-2')));
        self::assertTrue($this->refuses(fn (): ReloadInvoice => $gateway->finalize($draft->id, self::KEY.'-finalize-2')), 'it is finalized already');
        self::assertSame(1000, $gateway->invoice($draft->id)->netCents);
    }

    public function testAPaidInvoiceIsNotChargedASecondTime(): void
    {
        $gateway = new FakeReloadChargeGateway();
        $open = $this->open($gateway);

        $first = $gateway->pay($open->id, [], self::KEY.'-pay-1');

        self::assertSame(ReloadPayment::PAID, $first->kind);
        self::assertTrue($this->refuses(fn (): ReloadPayment => $gateway->pay($open->id, [], self::KEY.'-pay-2')), 'a new request for a paid invoice');
        self::assertTrue($this->refuses(fn () => $gateway->addItem(['invoice' => $open->id, 'amount' => 1000], self::KEY.'-item-2')));
        $gateway->discard($open->id);
        self::assertTrue($gateway->invoice($open->id)->isPaid(), 'a paid invoice cannot be voided');
    }

    public function testAnInvoiceThatWasWrittenOffIsNotChargedAndCanStillBePaidOnItsPageUntilItIsVoided(): void
    {
        $gateway = new FakeReloadChargeGateway();
        $paidLater = $this->open($gateway);
        $takenBack = $this->open($gateway, 'cus_test_fake', 4);
        $gateway->writeOff($paidLater->id);
        $gateway->writeOff($takenBack->id);

        self::assertSame(ReloadInvoice::STATUS_UNCOLLECTIBLE, $gateway->invoice($paidLater->id)->status);
        self::assertFalse($gateway->invoice($paidLater->id)->isOpen());
        self::assertTrue($this->refuses(fn (): ReloadPayment => $gateway->pay($paidLater->id, [], self::KEY.'-pay')), 'no card is charged for it');
        self::assertTrue($gateway->payOnItsPage($paidLater->id)->isPaid(), 'its page still takes a payment');

        $gateway->discard($takenBack->id);

        self::assertSame(ReloadInvoice::STATUS_VOID, $gateway->invoice($takenBack->id)->status, 'taking it back voids it');
        self::assertTrue($this->refuses(fn (): ReloadInvoice => $gateway->payOnItsPage($takenBack->id)), 'and then nobody can pay it');
        self::assertTrue($this->refuses(fn () => $gateway->writeOff($takenBack->id)), 'only an open invoice is written off');
    }

    public function testAChargeThatRepeatsItsKeyGetsTheFirstAnswerAndChargesNothing(): void
    {
        $gateway = new FakeReloadChargeGateway();
        $open = $this->open($gateway);

        $first = $gateway->pay($open->id, [], self::KEY.'-pay-1');
        $again = $gateway->pay($open->id, [], self::KEY.'-pay-1');

        self::assertSame($first, $again);
        self::assertSame(ReloadPayment::PAID, $again->kind);

        // A declined answer is kept under its key too, also after the card was replaced.
        $declined = $this->open($gateway, 'cus_test_decline', 4);
        $no = $gateway->pay($declined->id, [], 'reload-7-4-pay-1');
        $gateway->useCard('cus_test_decline', FakeReloadChargeGateway::CARD_PAYS);

        self::assertSame(ReloadPayment::DECLINED, $no->kind);
        self::assertSame(ReloadPayment::DECLINED, $gateway->pay($declined->id, [], 'reload-7-4-pay-1')->kind);
        self::assertSame(ReloadPayment::PAID, $gateway->pay($declined->id, [], 'reload-7-4-pay-2')->kind, 'a new key is a new charge');
    }

    public function testAnInvoiceOfAnotherProcessIsOpenAndIsNeverReportedAsPaidWithoutAnAmount(): void
    {
        $gateway = new FakeReloadChargeGateway();

        $rebuilt = $gateway->invoice('in_fake_3_7_cus_test_other_process');

        self::assertTrue($rebuilt->isOpen());
        self::assertSame(3, $rebuilt->reloadId);
        self::assertSame(7, $rebuilt->userId);
        self::assertSame(0, $rebuilt->netCents, 'its amount is not known here');
        self::assertTrue($this->refuses(fn (): ReloadPayment => $gateway->pay($rebuilt->id, [], self::KEY.'-pay')), 'so a card that pays is refused');
        self::assertTrue($gateway->invoice($rebuilt->id)->isOpen());

        // A card that does not pay needs no amount.
        self::assertSame(ReloadPayment::DECLINED, $gateway->pay('in_fake_4_7_cus_test_decline', [], 'reload-7-4-pay')->kind);
        self::assertTrue($this->refuses(fn (): ReloadInvoice => $gateway->invoice('in_test_not_a_fake')), 'an id of another kind is unknown');
    }

    private function draft(FakeReloadChargeGateway $gateway, string $customer = 'cus_test_fake', int $reload = 3): ReloadInvoice
    {
        return $gateway->createInvoice(['customer' => $customer, 'metadata' => ['user_id' => '7', 'reload_id' => (string) $reload]], sprintf('reload-7-%d-invoice', $reload));
    }

    /** A finalized invoice over 10 euros. */
    private function open(FakeReloadChargeGateway $gateway, string $customer = 'cus_test_fake', int $reload = 3): ReloadInvoice
    {
        $draft = $this->draft($gateway, $customer, $reload);
        $gateway->addItem(['invoice' => $draft->id, 'amount' => 1000], sprintf('reload-7-%d-item', $reload));

        return $gateway->finalize($draft->id, sprintf('reload-7-%d-finalize', $reload));
    }

    /** Whether the provider refuses the call the way a failed Stripe call arrives. */
    private function refuses(\Closure $call): bool
    {
        try {
            $call();
        } catch (ReloadGatewayUnavailable) {
            return true;
        }

        return false;
    }
}
