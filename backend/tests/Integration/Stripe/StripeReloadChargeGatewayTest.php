<?php

declare(strict_types=1);

namespace App\Tests\Integration\Stripe;

use App\Service\Billing\Reload\ReloadGatewayUnavailable;
use App\Service\Billing\Reload\ReloadInvoice;
use App\Service\Billing\Reload\ReloadPayment;
use App\Service\Billing\Reload\StripeReloadChargeGateway;
use App\Tests\Integration\Stripe\Mock\StripeMockHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;

/**
 * What the reload sends to Stripe and how Stripe's answers are read. The
 * SDK talks to a recording client here, so nothing reaches Stripe. The
 * parameters of every writing call are checked against the shape the
 * installed SDK declares for that endpoint.
 */
final class StripeReloadChargeGatewayTest extends TestCase
{
    private StripeMockHttpClient $stripe;

    protected function setUp(): void
    {
        $this->stripe = new StripeMockHttpClient();
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
    }

    public function testEveryWritingCallCarriesItsIdempotencyKeyAndTheParametersItWasGiven(): void
    {
        $this->stripe
            ->expect('POST', '/v1/customers', ['id' => 'cus_test_new'])
            ->expect('POST', '/v1/invoices', $this->invoice('in_test_gw', 'draft'))
            ->expect('POST', '/v1/invoiceitems', ['id' => 'ii_test_gw'])
            ->expect('POST', '/v1/invoices/in_test_gw/finalize', $this->invoice('in_test_gw', 'open'))
            ->expect('POST', '/v1/invoices/in_test_gw/pay', $this->invoice('in_test_gw', 'paid'));
        $gateway = $this->gateway();

        self::assertSame('cus_test_new', $gateway->createCustomer(['email' => 'ada@example.test', 'metadata' => ['user_id' => '42']], 'reload-42-7-customer'));
        $draft = $gateway->createInvoice([
            'customer' => 'cus_test_new',
            'collection_method' => 'charge_automatically',
            'auto_advance' => false,
            'automatic_tax' => ['enabled' => true],
            'currency' => 'eur',
            'pending_invoice_items_behavior' => 'exclude',
            'discounts' => '',
            'metadata' => ['type' => 'reload', 'user_id' => '42', 'reload_id' => '7'],
        ], 'reload-42-7-invoice');
        $gateway->addItem(['customer' => 'cus_test_new', 'invoice' => 'in_test_gw', 'amount' => 1000, 'currency' => 'eur', 'tax_behavior' => 'exclusive', 'description' => 'Synaplan usage reload'], 'reload-42-7-item');
        $open = $gateway->finalize('in_test_gw', 'reload-42-7-finalize');
        $payment = $gateway->pay('in_test_gw', ['payment_method' => 'pm_test_card', 'off_session' => false], 'reload-42-7-pay-pm_test_card-pending-1');

        self::assertSame('in_test_gw', $draft->id);
        self::assertNull($draft->hostedUrl);
        self::assertTrue($open->isOpen());
        self::assertSame('https://invoice.example.test/in_test_gw', $open->hostedUrl);
        self::assertSame(ReloadPayment::PAID, $payment->kind);
        self::assertSame(1000, $payment->invoice?->netCents);
        self::assertSame(7, $payment->invoice->reloadId);

        $calls = $this->stripe->captured();
        self::assertSame(
            ['reload-42-7-customer', 'reload-42-7-invoice', 'reload-42-7-item', 'reload-42-7-finalize', 'reload-42-7-pay-pm_test_card-pending-1'],
            array_map(self::idempotencyKeyOf(...), $calls),
        );
        // The SDK sends a boolean as the text Stripe's form encoding wants.
        self::assertSame('false', $calls[1]['params']['auto_advance'], 'Stripe never collects the invoice by itself');
        self::assertSame('', $calls[1]['params']['discounts'], 'sent as an empty value, which is how Stripe is told not to apply the customer\'s discount');
        self::assertSame(['auto_advance' => 'false'], $calls[3]['params'], 'and finalizing does not hand it over either');
        self::assertSame(['payment_method' => 'pm_test_card', 'off_session' => 'false'], $calls[4]['params']);
        $this->stripe->assertParamsMatchSdk();
    }

    public function testTheSubscriptionsCardIsTheSavedMethod(): void
    {
        $this->stripe->expect('GET', '/v1/subscriptions/sub_test_gw', ['id' => 'sub_test_gw', 'default_payment_method' => ['id' => 'pm_test_sub_card', 'type' => 'card']]);

        self::assertSame('pm_test_sub_card', $this->gateway()->savedMethod('cus_test_gw', 'sub_test_gw'));
        self::assertSame(1, \count($this->stripe->captured()), 'the customer is not asked when the subscription names a method');
    }

    public function testTheCustomersDefaultIsUsedWhenTheSubscriptionNamesNone(): void
    {
        $this->stripe
            ->expect('GET', '/v1/subscriptions/sub_test_gw', ['id' => 'sub_test_gw', 'default_payment_method' => null])
            ->expect('GET', '/v1/customers/cus_test_gw', ['id' => 'cus_test_gw', 'invoice_settings' => ['default_payment_method' => ['id' => 'pm_test_link', 'type' => 'link']]]);

        self::assertSame('pm_test_link', $this->gateway()->savedMethod('cus_test_gw', 'sub_test_gw'));
    }

    public function testAMethodThatIsNeitherACardNorLinkIsNotCharged(): void
    {
        $this->stripe->expect('GET', '/v1/subscriptions/sub_test_gw', ['id' => 'sub_test_gw', 'default_payment_method' => ['id' => 'pm_test_sepa', 'type' => 'sepa_debit']]);
        self::assertNull($this->gateway()->savedMethod('cus_test_gw', 'sub_test_gw'), 'a direct debit is not charged for a reload');

        $this->stripe
            ->expect('GET', '/v1/subscriptions/sub_test_none', ['id' => 'sub_test_none', 'default_payment_method' => null])
            ->expect('GET', '/v1/customers/cus_test_none', ['id' => 'cus_test_none', 'invoice_settings' => ['default_payment_method' => null]]);
        self::assertNull($this->gateway()->savedMethod('cus_test_none', 'sub_test_none'), 'no saved method at all');

        $this->stripe->expect('GET', '/v1/customers/cus_test_only', ['id' => 'cus_test_only', 'invoice_settings' => ['default_payment_method' => 'pm_test_not_expanded']]);
        self::assertNull($this->gateway()->savedMethod('cus_test_only', null), 'a method whose type is not known is not charged');
    }

    public function testTheSavedCardIsShownByItsNetworkItsLastDigitsAndItsExpiry(): void
    {
        $this->stripe->expect('GET', '/v1/subscriptions/sub_test_gw', ['id' => 'sub_test_gw', 'default_payment_method' => [
            'id' => 'pm_test_sub_card',
            'type' => 'card',
            'card' => ['brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 8, 'exp_year' => 2031, 'fingerprint' => 'fp_test_not_shown'],
        ]]);

        $card = $this->gateway()->savedCard('cus_test_gw', 'sub_test_gw');

        self::assertSame(['kind' => 'card', 'brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 8, 'exp_year' => 2031], $card?->toArray(), 'nothing else of the card leaves the gateway');
    }

    public function testLinkIsShownWithoutACardAndAnotherMethodIsNotShownAtAll(): void
    {
        $this->stripe
            ->expect('GET', '/v1/subscriptions/sub_test_gw', ['id' => 'sub_test_gw', 'default_payment_method' => null])
            ->expect('GET', '/v1/customers/cus_test_gw', ['id' => 'cus_test_gw', 'invoice_settings' => ['default_payment_method' => ['id' => 'pm_test_link', 'type' => 'link']]]);
        self::assertSame(['kind' => 'link', 'brand' => null, 'last4' => null, 'exp_month' => null, 'exp_year' => null], $this->gateway()->savedCard('cus_test_gw', 'sub_test_gw')?->toArray());

        $this->stripe->expect('GET', '/v1/subscriptions/sub_test_sepa', ['id' => 'sub_test_sepa', 'default_payment_method' => ['id' => 'pm_test_sepa', 'type' => 'sepa_debit']]);
        self::assertNull($this->gateway()->savedCard('cus_test_sepa', 'sub_test_sepa'), 'the method a reload does not charge is not the card on file');

        $this->stripe->expect('GET', '/v1/customers/cus_test_down', ['error' => ['type' => 'api_error', 'message' => 'Stripe is down.']], 500);
        $this->expectException(ReloadGatewayUnavailable::class);
        $this->gateway()->savedCard('cus_test_down', null);
    }

    public function testADeclinedCardIsAnAnswerWithStripesCode(): void
    {
        $this->stripe->expect('POST', '/v1/invoices/in_test_gw/pay', ['error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'message' => 'Your card was declined.']], 402);

        $payment = $this->gateway()->pay('in_test_gw', ['payment_method' => 'pm_test_card', 'off_session' => false], 'reload-42-7-pay-pm_test_card-pending-1');

        self::assertSame(ReloadPayment::DECLINED, $payment->kind);
        self::assertSame('card_declined', $payment->errorCode, 'the bank\'s own reason is not stored');
    }

    public function testAPaymentTheBankWantsConfirmedIsAnAnswerToo(): void
    {
        $this->stripe
            ->expect('POST', '/v1/invoices/in_test_gw/pay', ['error' => ['type' => 'invalid_request_error', 'code' => 'invoice_payment_intent_requires_action', 'message' => 'This payment requires additional user action.']], 402)
            ->expect('POST', '/v1/invoices/in_test_sca/pay', ['error' => ['type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'authentication_required', 'message' => 'Authentication required.']], 402)
            ->expect('POST', '/v1/invoices/in_test_400/pay', ['error' => ['type' => 'invalid_request_error', 'code' => 'authentication_required', 'message' => 'Authentication required.']], 400);
        $gateway = $this->gateway();

        self::assertSame(ReloadPayment::NEEDS_THE_PERSON, $gateway->pay('in_test_gw', ['off_session' => false], 'k1')->kind);
        self::assertSame(ReloadPayment::NEEDS_THE_PERSON, $gateway->pay('in_test_sca', ['off_session' => false], 'k2')->kind);
        self::assertSame(ReloadPayment::NEEDS_THE_PERSON, $gateway->pay('in_test_400', ['off_session' => false], 'k3')->kind);
    }

    public function testAChargeThatIsAcceptedAndNotSettledIsNotPaid(): void
    {
        $this->stripe->expect('POST', '/v1/invoices/in_test_gw/pay', $this->invoice('in_test_gw', 'open'));

        $payment = $this->gateway()->pay('in_test_gw', ['off_session' => false], 'k1');

        self::assertSame(ReloadPayment::PROCESSING, $payment->kind);
    }

    public function testAnyOtherErrorMeansTheCallWasNotCarriedOutAndThatStripeAnswered(): void
    {
        $this->stripe
            ->expect('POST', '/v1/invoices/in_test_gw/pay', ['error' => ['type' => 'api_error', 'message' => 'Something went wrong.']], 500)
            ->expect('POST', '/v1/invoices', ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such customer']], 400);
        $gateway = $this->gateway();

        $charge = $this->failure(fn (): ReloadPayment => $gateway->pay('in_test_gw', ['off_session' => false], 'k1'));
        $invoice = $this->failure(fn (): ReloadInvoice => $gateway->createInvoice(['customer' => 'cus_test_gone'], 'k2'));

        self::assertSame(ReloadGatewayUnavailable::REFUSED, $charge?->kind, 'a failed charge call is not an answer about the card, and Stripe keeps it under the key');
        self::assertSame(ReloadGatewayUnavailable::REFUSED, $invoice?->kind);
    }

    public function testAConnectionThatFailsLeavesNoAnswer(): void
    {
        ApiRequestor::setHttpClient(new class implements ClientInterface {
            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): never
            {
                throw new ApiConnectionException('Could not connect to Stripe.');
            }
        });

        $charge = $this->failure(fn (): ReloadPayment => $this->gateway()->pay('in_test_gw', ['off_session' => false], 'k1'));

        self::assertSame(ReloadGatewayUnavailable::NO_ANSWER, $charge?->kind, 'whether the charge went through is not known');
    }

    public function testAnInvoiceStripeDoesNotKnowIsToldApartAndCountsAsTakenBack(): void
    {
        $missing = ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such invoice: in_test_gone']];
        $this->stripe
            ->expect('GET', '/v1/invoices/in_test_gone', $missing, 404)
            ->expect('GET', '/v1/invoices/in_test_gone', $missing, 404);
        $gateway = $this->gateway();

        $read = $this->failure(fn (): ReloadInvoice => $gateway->invoice('in_test_gone'));
        $gateway->discard('in_test_gone');

        self::assertSame(ReloadGatewayUnavailable::NO_SUCH_INVOICE, $read?->kind);
        self::assertSame(2, \count($this->stripe->captured()), 'nothing is deleted or voided for an invoice that is gone');
    }

    public function testACustomerStripeCannotPlaceForTaxIsToldApartByStripesCode(): void
    {
        $unplaced = ['error' => ['type' => 'invalid_request_error', 'code' => 'customer_tax_location_invalid', 'message' => 'The customer has no valid location for tax.']];
        $this->stripe
            ->expect('POST', '/v1/invoices/in_test_tax/finalize', $unplaced, 400)
            ->expect('POST', '/v1/invoices', $unplaced, 400)
            ->expect('POST', '/v1/invoiceitems', $unplaced, 400);
        $gateway = $this->gateway();

        $finalize = $this->failure(fn (): ReloadInvoice => $gateway->finalize('in_test_tax', 'k1'));
        $create = $this->failure(fn (): ReloadInvoice => $gateway->createInvoice(['customer' => 'cus_test_unplaced'], 'k2'));
        $line = $this->failure(fn () => $gateway->addItem(['invoice' => 'in_test_tax', 'amount' => 1000], 'k3'));

        self::assertSame(ReloadGatewayUnavailable::TAX_LOCATION_MISSING, $finalize?->kind);
        self::assertSame(ReloadGatewayUnavailable::TAX_LOCATION_MISSING, $create?->kind);
        self::assertSame(ReloadGatewayUnavailable::TAX_LOCATION_MISSING, $line?->kind);
        self::assertSame(3, \count($this->stripe->captured()), 'the code says it: nothing else is asked');
    }

    public function testAFinalizeRefusedUnderAnotherCodeIsReadFromTheTaxStatusOfTheInvoice(): void
    {
        $refused = ['error' => ['type' => 'invalid_request_error', 'message' => 'This invoice cannot be finalized.']];
        $this->stripe
            ->expect('POST', '/v1/invoices/in_test_unplaced/finalize', $refused, 400)
            ->expect('GET', '/v1/invoices/in_test_unplaced', [...$this->invoice('in_test_unplaced', 'draft'), 'automatic_tax' => ['enabled' => true, 'status' => 'requires_location_inputs']])
            ->expect('POST', '/v1/invoices/in_test_placed/finalize', $refused, 400)
            ->expect('GET', '/v1/invoices/in_test_placed', [...$this->invoice('in_test_placed', 'draft'), 'automatic_tax' => ['enabled' => true, 'status' => 'complete']])
            ->expect('POST', '/v1/invoices/in_test_unread/finalize', $refused, 400)
            ->expect('GET', '/v1/invoices/in_test_unread', ['error' => ['type' => 'api_error', 'message' => 'Something went wrong.']], 500);
        $gateway = $this->gateway();

        $unplaced = $this->failure(fn (): ReloadInvoice => $gateway->finalize('in_test_unplaced', 'k1'));
        $placed = $this->failure(fn (): ReloadInvoice => $gateway->finalize('in_test_placed', 'k2'));
        $unread = $this->failure(fn (): ReloadInvoice => $gateway->finalize('in_test_unread', 'k3'));

        self::assertSame(ReloadGatewayUnavailable::TAX_LOCATION_MISSING, $unplaced?->kind, 'Stripe says on the invoice that it needs a location');
        self::assertSame(ReloadGatewayUnavailable::REFUSED, $placed?->kind, 'another reason stays what it was');
        self::assertSame(ReloadGatewayUnavailable::REFUSED, $unread?->kind, 'and so does one that could not be looked up');
    }

    public function testADraftIsDeletedAndAnOpenInvoiceIsVoidedWhenItIsTakenBack(): void
    {
        $this->stripe
            ->expect('GET', '/v1/invoices/in_test_draft', $this->invoice('in_test_draft', 'draft'))
            ->expect('DELETE', '/v1/invoices/in_test_draft', ['id' => 'in_test_draft', 'deleted' => true])
            ->expect('GET', '/v1/invoices/in_test_open', $this->invoice('in_test_open', 'open'))
            ->expect('POST', '/v1/invoices/in_test_open/void', $this->invoice('in_test_open', 'void'))
            ->expect('GET', '/v1/invoices/in_test_paid', $this->invoice('in_test_paid', 'paid'));
        $gateway = $this->gateway();

        $gateway->discard('in_test_draft');
        $gateway->discard('in_test_open');
        $gateway->discard('in_test_paid');

        self::assertSame(1, $this->stripe->countCalls('DELETE', '/v1/invoices/in_test_draft'));
        self::assertSame(1, $this->stripe->countCalls('POST', '/v1/invoices/in_test_open/void'));
        self::assertSame(5, \count($this->stripe->captured()), 'a paid invoice is left alone');
    }

    /** What a call to the gateway failed with, or null when it did not fail. */
    private function failure(\Closure $call): ?ReloadGatewayUnavailable
    {
        try {
            $call();
        } catch (ReloadGatewayUnavailable $failure) {
            return $failure;
        }

        return null;
    }

    private function gateway(): StripeReloadChargeGateway
    {
        return new StripeReloadChargeGateway('sk_test_gateway', new NullLogger());
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(string $id, string $status): array
    {
        return [
            'id' => $id,
            'object' => 'invoice',
            'status' => $status,
            'currency' => 'eur',
            'total' => 1190,
            'total_excluding_tax' => 1000,
            'hosted_invoice_url' => 'draft' === $status ? null : 'https://invoice.example.test/'.$id,
            'metadata' => ['type' => 'reload', 'user_id' => '42', 'reload_id' => '7'],
        ];
    }

    /**
     * The idempotency key a captured request was sent with.
     *
     * @param array{headers: list<string>} $call
     */
    private static function idempotencyKeyOf(array $call): ?string
    {
        foreach ($call['headers'] as $header) {
            if (0 === stripos($header, 'Idempotency-Key:')) {
                return trim(substr($header, \strlen('Idempotency-Key:')));
            }
        }

        return null;
    }
}
