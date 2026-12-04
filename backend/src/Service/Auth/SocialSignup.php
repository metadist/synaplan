<?php

declare(strict_types=1);

namespace App\Service\Auth;

/**
 * Which account provider ids come from a social or single sign-on sign-up:
 * every {@see SignupDoor} except the email form, plus OIDC accounts.
 */
final class SocialSignup
{
    /** OIDC single sign-on is no sign-up door; its accounts get this provider id. */
    private const OIDC_PROVIDER = 'keycloak';

    public static function isSocialProvider(string $providerId): bool
    {
        if (self::OIDC_PROVIDER === $providerId) {
            return true;
        }
        $door = SignupDoor::tryFrom($providerId);

        return null !== $door && SignupDoor::Email !== $door;
    }
}
