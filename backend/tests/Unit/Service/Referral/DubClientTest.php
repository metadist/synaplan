<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Referral;

use App\Service\Referral\DubClient;
use App\Service\Referral\DubRequestFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class DubClientTest extends TestCase
{
    private const KEY = 'dub_test_not_a_real_key';

    public function testWithoutAKeyNothingIsSent(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            self::fail('No request without DUB_API_KEY');
        });
        $client = new DubClient($http, '  ');

        self::assertFalse($client->isConfigured());
        $this->expectException(DubRequestFailed::class);
        $client->trackLead('Rk4jQnU2tV9xLb1A', 7, 'ada@example.com');
    }

    public function testALeadSendsTheClickTheAccountIdAndTheAddress(): void
    {
        $seen = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = [$method, $url, $options['normalized_headers']['authorization'][0] ?? null, json_decode($options['body'], true)];

            return new MockResponse('{"click":{"id":"Rk4jQnU2tV9xLb1A"}}', ['http_code' => 200]);
        });

        (new DubClient($http, self::KEY))->trackLead('Rk4jQnU2tV9xLb1A', 7, 'ada@example.com');

        self::assertSame('POST', $seen[0]);
        self::assertSame('https://api.dub.co/track/lead', $seen[1]);
        self::assertSame('Authorization: Bearer '.self::KEY, $seen[2]);
        self::assertSame([
            'clickId' => 'Rk4jQnU2tV9xLb1A',
            'eventName' => 'Sign Up',
            'customerExternalId' => '7',
            'customerEmail' => 'ada@example.com',
            'mode' => 'wait',
        ], $seen[3]);
    }

    public function testASaleSendsTheNetAmountAndTheInvoiceAsItsKey(): void
    {
        $body = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$body): MockResponse {
            $body = json_decode($options['body'], true);

            return new MockResponse('{}', ['http_code' => 200]);
        });

        (new DubClient($http, self::KEY))->trackSale(7, 'in_123', 2521, 'EUR');

        self::assertSame([
            'customerExternalId' => '7',
            'amount' => 2521,
            'currency' => 'eur',
            'invoiceId' => 'in_123',
            'paymentProcessor' => 'stripe',
            'eventName' => 'Invoice paid',
            'leadEventName' => 'Sign Up',
        ], $body);
    }

    public function testAnInvoiceDubAlreadyHasIsNoFailure(): void
    {
        $client = new DubClient(new MockHttpClient(new MockResponse('{}', ['http_code' => 409])), self::KEY);

        $client->trackSale(7, 'in_123', 2521, 'eur');
        $this->addToAssertionCount(1);
    }

    public function testASaleDubRecordedIsDone(): void
    {
        $answer = '{"eventName":"Invoice paid","customer":{"id":"cus_1","externalId":"7"},"sale":{"amount":2521,"currency":"eur","invoiceId":"in_123"}}';
        $client = new DubClient(new MockHttpClient(new MockResponse($answer, ['http_code' => 200])), self::KEY);

        $client->trackSale(7, 'in_123', 2521, 'eur');
        $this->addToAssertionCount(1);
    }

    /**
     * Dub answers 200 and records nothing while the account's customer is not
     * known yet, because the lead is still on its way. The first invoice of a
     * new account races its lead, so this must be tried again.
     */
    public function testASaleWithoutACustomerYetIsTriedAgain(): void
    {
        $answer = '{"eventName":"Invoice paid","customer":null,"sale":null}';
        $client = new DubClient(new MockHttpClient(new MockResponse($answer, ['http_code' => 200])), self::KEY);

        try {
            $client->trackSale(7, 'in_123', 2521, 'eur');
            self::fail('A sale Dub did not record must throw');
        } catch (DubRequestFailed $e) {
            self::assertTrue($e->isRetryable());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testALeadAnswerIsNotReadAsASale(): void
    {
        $client = new DubClient(new MockHttpClient(new MockResponse('{"click":{"id":"Rk4jQnU2tV9xLb1A"},"customer":null}', ['http_code' => 200])), self::KEY);

        $client->trackLead('Rk4jQnU2tV9xLb1A', 7, null);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{0: int, 1: bool, 2: bool}>
     */
    public static function answers(): iterable
    {
        yield 'rate limit' => [429, false, true];
        yield 'Dub down' => [503, false, true];
        yield 'refused key' => [401, false, false];
        yield 'unknown click' => [404, false, false];
        yield 'lead of the sale not recorded yet' => [404, true, true];
        yield 'bad request' => [422, true, false];
    }

    #[DataProvider('answers')]
    public function testEachAnswerIsRetryableOrFinal(int $status, bool $sale, bool $retryable): void
    {
        $client = new DubClient(new MockHttpClient(new MockResponse('{"error":{}}', ['http_code' => $status])), self::KEY);

        try {
            $sale ? $client->trackSale(7, 'in_1', 100, 'eur') : $client->trackLead('Rk4jQnU2tV9xLb1A', 7, null);
            self::fail('A '.$status.' must throw');
        } catch (DubRequestFailed $e) {
            self::assertSame($retryable, $e->isRetryable());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
        }
    }

    public function testANetworkFailureIsRetryable(): void
    {
        $client = new DubClient(new MockHttpClient(static fn (): never => throw new TransportException('connection reset')), self::KEY);

        try {
            $client->trackLead('Rk4jQnU2tV9xLb1A', 7, null);
            self::fail('A transport failure must throw');
        } catch (DubRequestFailed $e) {
            self::assertTrue($e->isRetryable());
        }
    }
}
