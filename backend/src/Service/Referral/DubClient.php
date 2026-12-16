<?php

declare(strict_types=1);

namespace App\Service\Referral;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reports referral conversions to Dub (https://dub.co/docs/api-reference).
 *
 * Off unless `DUB_API_KEY` holds a workspace key. Sends the account id as
 * Dub's `customerExternalId`, the address for the lead, and the amount of a
 * paid subscription invoice without tax. Nothing else about the account.
 */
final readonly class DubClient
{
    public const API_URL = 'https://api.dub.co';
    public const LEAD_EVENT = 'Sign Up';
    public const SALE_EVENT = 'Invoice paid';

    private const TIMEOUT_SECONDS = 10;

    public function __construct(
        private HttpClientInterface $http,
        private string $dubApiKey,
    ) {
    }

    public function isConfigured(): bool
    {
        return '' !== trim($this->dubApiKey);
    }

    /**
     * @throws DubRequestFailed
     */
    public function trackLead(string $clickId, int $userId, ?string $email): void
    {
        $this->post('/track/lead', array_filter([
            'clickId' => $clickId,
            'eventName' => self::LEAD_EVENT,
            'customerExternalId' => (string) $userId,
            'customerEmail' => $email,
            'mode' => 'wait',
        ], static fn (mixed $value): bool => null !== $value && '' !== $value), false);
    }

    /**
     * Dub records one sale per invoice id; a second report of the same
     * invoice changes nothing.
     *
     * @throws DubRequestFailed
     */
    public function trackSale(int $userId, string $invoiceId, int $amountCents, string $currency): void
    {
        $this->post('/track/sale', [
            'customerExternalId' => (string) $userId,
            'amount' => $amountCents,
            'currency' => strtolower($currency),
            'invoiceId' => $invoiceId,
            'paymentProcessor' => 'stripe',
            'eventName' => self::SALE_EVENT,
            'leadEventName' => self::LEAD_EVENT,
        ], true);
    }

    /**
     * @param array<string, mixed> $body
     * @param bool                 $retryNotFound a sale's customer exists once its lead is recorded
     *
     * @throws DubRequestFailed
     */
    private function post(string $path, array $body, bool $retryNotFound): void
    {
        if (!$this->isConfigured()) {
            throw DubRequestFailed::final('DUB_API_KEY is not set');
        }

        try {
            $status = $this->http->request('POST', self::API_URL.$path, [
                'auth_bearer' => trim($this->dubApiKey),
                'json' => $body,
                'timeout' => self::TIMEOUT_SECONDS,
            ])->getStatusCode();
        } catch (ExceptionInterface $e) {
            throw DubRequestFailed::retryable(sprintf('Dub %s could not be reached: %s', $path, $e->getMessage()));
        }

        // 409: this invoice or lead is recorded already.
        if (($status >= 200 && $status < 300) || 409 === $status) {
            return;
        }
        $message = sprintf('Dub %s answered %d', $path, $status);
        if (429 === $status || $status >= 500 || ($retryNotFound && 404 === $status)) {
            throw DubRequestFailed::retryable($message);
        }

        throw DubRequestFailed::final($message);
    }
}
