<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Auth\Provider\OidcPartnerSource;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;

/**
 * The provider registry as the `OIDC_*` variables configure it, for tests.
 */
final class OidcProvidersFixture
{
    public static function main(
        string $discoveryUrl,
        string $clientId = 'test-client-id',
        string $clientSecret = 'test-client-secret',
        string $bearerAudience = '',
        string $scopes = 'openid email profile offline_access',
    ): OidcProviders {
        return new OidcProviders($discoveryUrl, $clientId, $clientSecret, $bearerAudience, $scopes);
    }

    /** No `OIDC_DISCOVERY_URL`: no main provider. */
    public static function none(): OidcProviders
    {
        return new OidcProviders('', '', '', '', '');
    }

    /**
     * The main provider and partners that only the test names.
     */
    public static function withPartners(string $discoveryUrl, OidcProvider ...$partners): OidcProviders
    {
        $source = new class(array_values($partners)) implements OidcPartnerSource {
            /** @param list<OidcProvider> $partners */
            public function __construct(private readonly array $partners)
            {
            }

            public function partners(): array
            {
                return $this->partners;
            }
        };

        return new OidcProviders($discoveryUrl, 'test-client-id', 'test-client-secret', '', 'openid email profile offline_access', [$source]);
    }
}
