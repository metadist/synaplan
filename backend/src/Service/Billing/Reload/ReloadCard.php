<?php

declare(strict_types=1);

namespace App\Service\Billing\Reload;

/**
 * What a person is shown of the saved payment method a reload charges:
 * enough to recognize it, and nothing that could pay.
 *
 * Read from the payment provider by a {@see ReloadChargeGateway}, for the
 * billing page ({@see ReloadRecords::card()}). It is never stored.
 */
final readonly class ReloadCard
{
    public const KIND_CARD = 'card';
    public const KIND_LINK = 'link';

    /**
     * @param string      $kind     `card` or `link`
     * @param string|null $brand    the card network as the provider names it, such as `visa`; null for Link
     * @param string|null $last4    the last four digits of the card; null for Link
     * @param int|null    $expMonth the month the card expires in, 1 to 12
     * @param int|null    $expYear  the year the card expires in, four digits
     */
    public function __construct(
        public string $kind,
        public ?string $brand = null,
        public ?string $last4 = null,
        public ?int $expMonth = null,
        public ?int $expYear = null,
    ) {
    }

    /**
     * @return array{kind: string, brand: string|null, last4: string|null, exp_month: int|null, exp_year: int|null}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'brand' => $this->brand,
            'last4' => $this->last4,
            'exp_month' => $this->expMonth,
            'exp_year' => $this->expYear,
        ];
    }
}
