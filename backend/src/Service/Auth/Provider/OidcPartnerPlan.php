<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

use App\Model\AccountLevel;

/**
 * Who pays for the people of a sign-in partner, from the partner's entry.
 *
 * With `payer` `partner` the partner bills its people itself: every one of
 * them gets the entry's `level` here, and this install sells them no plan.
 * `accountUrl` is the partner's own platform, where a person manages their
 * account. Both may come per person from the access token instead
 * (`levelClaim`, `accountUrlClaim`), when the partner sends them. A token
 * that sends neither, or a value that is not usable, leaves the entry's.
 *
 * Without `payer` (or with `account`) nothing here applies: a partner's
 * person buys a plan like anyone else.
 */
final readonly class OidcPartnerPlan
{
    public const PAYER_ACCOUNT = 'account';
    public const PAYER_PARTNER = 'partner';

    /** The levels a partner can give: the plans a person could buy here. */
    public const LEVELS = AccountLevel::SEATS;

    public const URL_MAX = 512;

    public function __construct(
        public bool $partnerPays = false,
        public string $level = '',
        public string $accountUrl = '',
        public string $levelClaim = '',
        public string $accountUrlClaim = '',
        private bool $allowHttp = false,
    ) {
    }

    /**
     * The level of the person these claims describe: the token's, when the
     * entry names a claim and the token carries one of {@see LEVELS} there
     * (any casing), the entry's otherwise.
     *
     * @param array<string, mixed> $claims the validated access token
     */
    public function levelFor(array $claims): string
    {
        $claimed = '' !== $this->levelClaim ? ($claims[$this->levelClaim] ?? null) : null;
        if (is_string($claimed) && in_array(strtoupper(trim($claimed)), self::LEVELS, true)) {
            return strtoupper(trim($claimed));
        }

        return $this->level;
    }

    /**
     * Where this person manages their account at the partner: the token's
     * address, when the entry names a claim and the token carries a usable
     * address there, the entry's otherwise. Null when there is none.
     *
     * @param array<string, mixed> $claims the validated access token
     */
    public function accountUrlFor(array $claims): ?string
    {
        $claimed = '' !== $this->accountUrlClaim ? ($claims[$this->accountUrlClaim] ?? null) : null;
        if (is_string($claimed) && self::isAccountUrl(trim($claimed), $this->allowHttp)) {
            return trim($claimed);
        }

        return '' !== $this->accountUrl ? $this->accountUrl : null;
    }

    /**
     * An address a person's browser may be sent to: `https` (`http` only
     * where the caller allows it), with a host, without a user part, and
     * short enough to keep.
     */
    public static function isAccountUrl(string $url, bool $allowHttp): bool
    {
        if ('' === $url || strlen($url) > self::URL_MAX || 1 === preg_match('/[\x00-\x20"<>\\\\^`{|}\x7F]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);

        return 'https' === $scheme || ('http' === $scheme && $allowHttp);
    }
}
