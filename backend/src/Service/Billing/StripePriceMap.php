<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Model\AccountLevel;

/**
 * The Stripe price of each paid level, one environment slot per level:
 * `STRIPE_PRICE_EDU`, `_CORE`, `_PRO`, `_LPRO`, `_TEAM`, `_BUSINESS`.
 *
 * The map is read in both directions. A checkout asks for the price of a
 * level. A webhook, a renewal invoice and a sync ask which level a price
 * pays for. The second answer must be one level or none: a payment on a
 * price that sits in two slots would give a different level depending on
 * which slot is read first. So a price id that is used twice names no
 * level, {@see self::shared()} reports it, and nothing is sold until the
 * slots are fixed ({@see PlanAvailability}).
 *
 * An empty slot and the placeholder of an env template count as "no
 * price". The LPRO slot holds the price the Pro subscribers of before the
 * seats are on. It maps their payments to Legacy Pro and is never offered.
 */
final readonly class StripePriceMap
{
    /** The slot placeholder every level shares in older env templates. */
    private const PLACEHOLDER = 'price_xxx';

    /**
     * The filled slots, lowest level first.
     *
     * @var array<string, string> level ⇒ Stripe price id
     */
    private array $prices;

    /**
     * Keeps the slots that hold a price id. A level that is not paid, an
     * empty slot and a template placeholder are left out.
     *
     * @param array<string, string> $slots level ⇒ what its environment slot holds
     */
    public function __construct(array $slots)
    {
        $prices = [];
        // Only a paid level has a slot; the order of the registry is kept.
        foreach (AccountLevel::PAID as $level) {
            $price = trim($slots[$level] ?? '');
            if ('' !== $price && !self::isPlaceholder($price)) {
                $prices[$level] = $price;
            }
        }

        $this->prices = $prices;
    }

    /** The name of the environment variable that holds the price of a level. */
    public static function envName(string $level): string
    {
        return 'STRIPE_PRICE_'.strtoupper($level);
    }

    /**
     * Every level that has a price.
     *
     * @return array<string, string> level ⇒ Stripe price id
     */
    public function all(): array
    {
        return $this->prices;
    }

    /** The price of a level, or null when its slot is empty. The code is matched as written. */
    public function priceOf(string $level): ?string
    {
        return $this->prices[$level] ?? null;
    }

    /**
     * The level a price pays for. Null for a price in no slot, and for a
     * price in more than one.
     */
    public function levelOf(?string $priceId): ?string
    {
        if (null === $priceId || '' === $priceId) {
            return null;
        }
        $levels = array_keys($this->prices, $priceId, true);

        return 1 === count($levels) ? $levels[0] : null;
    }

    /**
     * The price ids that sit in more than one slot, each with its levels.
     * Empty when the slots are right.
     *
     * @return array<string, list<string>> Stripe price id ⇒ levels
     */
    public function shared(): array
    {
        $shared = [];
        foreach (array_unique($this->prices) as $priceId) {
            $levels = array_keys($this->prices, $priceId, true);
            if (count($levels) > 1) {
                $shared[$priceId] = $levels;
            }
        }

        return $shared;
    }

    /** True when at least one level that is sold has a price. */
    public function hasSellablePrice(): bool
    {
        return [] !== array_intersect_key($this->prices, array_flip(AccountLevel::SELLABLE));
    }

    /**
     * What an env template writes into a slot instead of a price:
     * `price_xxx`, or `price_pro` and `price_pro_monthly` and the same
     * pattern for every other paid level. It counts as no price in any
     * slot: an operator who moves the value of `STRIPE_PRICE_PRO` into
     * `STRIPE_PRICE_LPRO` may move a placeholder. A Stripe price id never
     * looks like that.
     */
    private static function isPlaceholder(string $price): bool
    {
        if (self::PLACEHOLDER === $price) {
            return true;
        }
        // Any paid level's stem, whichever slot it was copied into.
        foreach (AccountLevel::PAID as $level) {
            $stem = 'price_'.strtolower($level);
            if ($stem === $price || $stem.'_monthly' === $price) {
                return true;
            }
        }

        return false;
    }
}
