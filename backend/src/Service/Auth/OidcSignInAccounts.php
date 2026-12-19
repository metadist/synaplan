<?php

declare(strict_types=1);

namespace App\Service\Auth;

use App\Entity\User;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\OidcUserService;

/**
 * The account door of an OIDC sign-in: the main provider's rules
 * ({@see OidcUserService}) or a partner's ({@see OidcPartnerAccounts}).
 */
final readonly class OidcSignInAccounts
{
    public function __construct(
        private OidcUserService $main,
        private OidcPartnerAccounts $partners,
    ) {
    }

    /**
     * @param array<string, mixed> $claims claims `$provider` vouched for
     *
     * @throws OidcAccessDeniedException when the provider's rules refuse the account
     * @throws \Throwable                when the main provider refuses the email, or the account cannot be stored
     */
    public function signIn(OidcProvider $provider, array $claims, ?string $refreshToken, ?string $language): User
    {
        return $provider->isMain()
            ? $this->main->findOrCreateFromClaims($claims, $refreshToken, $language)
            : $this->partners->signIn($provider, $claims, $language);
    }
}
