<?php

declare(strict_types=1);

namespace Plugin\SynaScriber\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the administrator of a Jitsi or an OpenTalk needs from this Synaplan,
 * so the plugin page can hand it over in one copy: the sign-in issuer and
 * audience for the Jitsi button, and the release whose kit and image match.
 */
final readonly class PartnerSetup
{
    private const RELEASE = '/^\d+\.\d+\.\d+$/';
    /** OIDC_DISCOVERY_URL may name the discovery document itself; the kits need the issuer. */
    private const DISCOVERY_DOCUMENT = '#/\.well-known/openid-configuration$#';

    public function __construct(
        #[Autowire(env: 'OIDC_DISCOVERY_URL')]
        private string $oidcIssuer,
        #[Autowire(env: 'OIDC_CLIENT_ID')]
        private string $oidcClientId,
        #[Autowire(env: 'OIDC_BEARER_AUDIENCE')]
        private string $bearerAudience,
        #[Autowire('%env(default:app_version_default:APP_VERSION)%')]
        private string $appVersion,
    ) {
    }

    /**
     * @return array{issuer: string, audience: string, release: ?string}
     */
    public function view(): array
    {
        return [
            'issuer' => $this->issuer(),
            'audience' => '' !== trim($this->bearerAudience) ? trim($this->bearerAudience) : trim($this->oidcClientId),
            'release' => 1 === preg_match(self::RELEASE, $this->appVersion) ? $this->appVersion : null,
        ];
    }

    private function issuer(): string
    {
        $url = rtrim(trim($this->oidcIssuer), '/');

        return rtrim(preg_replace(self::DISCOVERY_DOCUMENT, '', $url) ?? $url, '/');
    }
}
