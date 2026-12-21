<?php

declare(strict_types=1);

namespace App\Service\Iam\Partner;

/**
 * Why a change to a partner or to an account's partner is refused. The
 * value is the error code of the answer.
 */
enum PartnerRefusal: string
{
    /** The account signs in through a partner: its partner is the sign-in's. */
    case SetBySignIn = 'PARTNER_SET_BY_SIGN_IN';
    /** A paused partner takes no new customer. */
    case Paused = 'PARTNER_PAUSED';
    /** The `PARTNERS` variable names the partner: change it there. */
    case FromEnvironment = 'PARTNER_FROM_ENVIRONMENT';
    /** A partner with customers, or with a sign-in, is not removed. */
    case InUse = 'PARTNER_IN_USE';
    /** The account is another partner's customer. */
    case OtherPartner = 'PARTNER_OTHER_PARTNER';
    /** No account has the address. */
    case AccountNotFound = 'PARTNER_ACCOUNT_NOT_FOUND';
    /** No partner has the id. */
    case NotFound = 'PARTNER_NOT_FOUND';
    /** The slug or the affiliate reference belongs to another partner. */
    case Taken = 'PARTNER_TAKEN';
    /** A field of the request breaks a rule. */
    case Invalid = 'PARTNER_INVALID';

    public function status(): int
    {
        return match ($this) {
            self::AccountNotFound, self::NotFound => 404,
            self::Invalid => 400,
            default => 409,
        };
    }
}
