<?php

declare(strict_types=1);

namespace App\Model;

/**
 * How an account was created, as stored in BUSER.BORIGIN.
 *
 * The door that creates an account writes it, with a reference in
 * BUSER.BORIGINREF that says which door of that kind, and nothing changes it
 * afterwards. It is not the sign-in provider (BPROVIDERID): `local` covers
 * self sign-up, admin-made, setup and pay-first accounts alike.
 */
enum AccountOrigin: string
{
    /** The case values, for the OpenAPI enum. */
    public const VALUES = ['signup', 'admin', 'setup', 'oidc', 'partner', 'provisioned', 'channel', 'system', 'unknown'];

    /** The reference the backfill writes on a signup or setup origin it estimated. */
    public const REF_ESTIMATED = 'backfill';

    /**
     * The reference of a local test account: one per seat, on a development
     * install only ({@see \App\Security\LocalTestAccountGate}).
     */
    public const REF_LOCAL_TEST = 'localtest';

    /** Longest reference the column holds. */
    public const REF_MAX_LENGTH = 191;

    /** Self sign-up. Ref: `email`, `code`, `google`, `github`, `apple`, `checkout`, or `backfill` when estimated. */
    case Signup = 'signup';

    /** People → Users, "Add user". Ref: the id of the administrator. */
    case Admin = 'admin';

    /** The first administrator of an install. Ref: `wizard` or `bootstrap`. */
    case Setup = 'setup';

    /** The first sign-in through the install's own identity provider. Ref: the issuer. */
    case Oidc = 'oidc';

    /** The first sign-in through a partner's identity provider. Ref: the partner's slug. */
    case Partner = 'partner';

    /** The provisioning API of an integration. Ref: the external source, e.g. `nextcloud`. */
    case Provisioned = 'provisioned';

    /** A channel identity. Ref: `guest`, `email` or `whatsapp`. */
    case Channel = 'channel';

    /** Fixtures and system accounts. Ref: `fixture`, or `localtest` for a local test account. */
    case System = 'system';

    /** An account from before origins were recorded that the backfill could not place. */
    case Unknown = 'unknown';

    /** A stored value this build does not know reads as unknown. */
    public static function fromStored(string $value): self
    {
        return self::tryFrom($value) ?? self::Unknown;
    }

    /**
     * Only the door that creates an account writes these. Trimmed, cut to
     * the column, and empty as null.
     */
    public static function normalizeRef(?string $ref): ?string
    {
        if (null === $ref) {
            return null;
        }
        $ref = trim($ref);
        if ('' === $ref) {
            return null;
        }

        return mb_substr($ref, 0, self::REF_MAX_LENGTH);
    }
}
