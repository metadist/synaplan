<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing\Reload;

use App\Service\Billing\Reload\ReloadInvoice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Stripe\Invoice;

/**
 * How a Stripe invoice reads to the reload code: whether it is a reload,
 * whose, and how much of it is credit. The credit is the total without
 * tax (money rule M5), whichever fields the invoice's API version has.
 */
final class ReloadInvoiceTest extends TestCase
{
    private const METADATA = ['type' => 'reload', 'user_id' => '42', 'reload_id' => '7'];

    public function testAReloadInvoiceNamesItsAccountAndItsReload(): void
    {
        $invoice = ReloadInvoice::fromStripe(Invoice::constructFrom([
            'id' => 'in_test_read',
            'status' => 'paid',
            'currency' => 'EUR',
            'total' => 1190,
            'total_excluding_tax' => 1000,
            'hosted_invoice_url' => 'https://invoice.example.test/in_test_read',
            'metadata' => self::METADATA,
        ]));

        self::assertSame('in_test_read', $invoice->id);
        self::assertTrue($invoice->isPaid());
        self::assertFalse($invoice->isOpen());
        self::assertSame('eur', $invoice->currency);
        self::assertSame(1000, $invoice->netCents);
        self::assertSame(42, $invoice->userId);
        self::assertSame(7, $invoice->reloadId);
        self::assertSame('https://invoice.example.test/in_test_read', $invoice->hostedUrl);
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function totals(): iterable
    {
        yield 'tax on top, Stripe\'s own field' => [['total' => 1190, 'total_excluding_tax' => 1000], 1000];
        yield 'tax included, Stripe\'s own field' => [['total' => 1000, 'total_excluding_tax' => 840], 840];
        yield 'no tax at all' => [['total' => 1000, 'total_excluding_tax' => 1000], 1000];
        yield 'tax on top, listed per rate' => [['total' => 1190, 'total_taxes' => [['amount' => 190, 'tax_behavior' => 'exclusive']]], 1000];
        yield 'tax included, listed per rate' => [['total' => 1000, 'total_taxes' => [['amount' => 100, 'tax_behavior' => 'inclusive'], ['amount' => 60, 'tax_behavior' => 'inclusive']]], 840];
        yield 'an older API version with one tax field' => [['total' => 1190, 'tax' => 190], 1000];
        yield 'a total and nothing about tax' => [['total' => 1000], 1000];
    }

    /** @param array<string, mixed> $amounts */
    #[DataProvider('totals')]
    public function testTheAmountWithoutTaxIsRead(array $amounts, int $netCents): void
    {
        $invoice = ReloadInvoice::fromStripe(Invoice::constructFrom(['id' => 'in_test_net', 'status' => 'paid', 'currency' => 'eur', 'metadata' => self::METADATA, ...$amounts]));

        self::assertSame($netCents, $invoice->netCents);
    }

    public function testAnInvoiceWithoutTheReloadMarkIsNoReloadWhateverElseItNames(): void
    {
        $subscription = Invoice::constructFrom(['id' => 'in_test_sub', 'status' => 'paid', 'currency' => 'eur', 'total' => 1900]);
        $topup = Invoice::constructFrom(['id' => 'in_test_topup', 'status' => 'paid', 'currency' => 'eur', 'total' => 1000, 'metadata' => ['type' => 'topup', 'user_id' => '42', 'reload_id' => '7']]);

        self::assertFalse(ReloadInvoice::isReload($subscription));
        self::assertFalse(ReloadInvoice::isReload($topup));
        self::assertNull(ReloadInvoice::fromStripe($topup)->reloadId, 'ids under another type are not read');
        self::assertNull(ReloadInvoice::fromStripe($topup)->userId);
    }

    /** @return iterable<string, array{mixed}> */
    public static function idsThatNameNothing(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'negative' => ['-7'];
        yield 'not a number' => ['7 OR 1=1'];
        yield 'a fraction' => ['7.5'];
    }

    #[DataProvider('idsThatNameNothing')]
    public function testAReloadIdThatIsNoPositiveWholeNumberNamesNoReload(mixed $id): void
    {
        $metadata = ['type' => 'reload', 'user_id' => '42'];
        if (null !== $id) {
            $metadata['reload_id'] = $id;
        }

        $invoice = ReloadInvoice::fromStripe(Invoice::constructFrom(['id' => 'in_test_id', 'status' => 'paid', 'currency' => 'eur', 'total' => 1000, 'metadata' => $metadata]));

        self::assertTrue(ReloadInvoice::isReload(Invoice::constructFrom(['id' => 'in_test_id', 'metadata' => $metadata])));
        self::assertNull($invoice->reloadId);
    }

    public function testADraftHasNoPageYet(): void
    {
        $draft = ReloadInvoice::fromStripe(Invoice::constructFrom(['id' => 'in_test_draft', 'status' => 'draft', 'currency' => 'eur', 'total' => 0, 'hosted_invoice_url' => null, 'metadata' => self::METADATA]));

        self::assertNull($draft->hostedUrl);
        self::assertFalse($draft->isOpen());
        self::assertFalse($draft->isPaid());
    }
}
