<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

use App\Entity\User;

/**
 * Whether a sign-in partner still vouches for one of its accounts.
 *
 * An account a partner manages (`oidc_partner` in its details) is usable
 * only while that partner is known and turned on. The firewall's account
 * check asks on every authenticated request, so turning a partner off ends
 * every session of its accounts at their next request: the OIDC cookies,
 * the app cookies, the app's tokens and API keys alike. Every other account
 * passes.
 */
final readonly class PartnerAccountGate
{
    public function __construct(
        private OidcProviders $providers,
    ) {
    }

    public function admits(User $user): bool
    {
        $slug = $user->getOidcPartner();

        return null === $slug || null !== $this->providers->get(OidcProvider::PARTNER_PREFIX.$slug);
    }
}
