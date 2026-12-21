<?php

declare(strict_types=1);

namespace App\Service\Auth\Provider;

/**
 * How this install talks to one OpenID Connect provider: where it
 * describes itself, which client this install is there, and what a token
 * has to carry.
 *
 * The client secret leaves this object only for a call to the provider's
 * token or revocation endpoint ({@see self::secret()}), and it is masked in
 * debug output.
 */
final readonly class OidcClient
{
    /** Where a provider's discovery document lies below its issuer (OpenID Connect Discovery 1.0, section 4). */
    public const DISCOVERY_PATH = '/.well-known/openid-configuration';

    /**
     * @param string      $discoveryUrl the issuer's base address, or its full discovery address; see {@see self::issuerBase()}
     * @param string|null $issuer       the issuer a token must carry; null takes the discovery document's
     * @param string|null $audience     the `aud` a token must carry; null checks none on the session path
     */
    public function __construct(
        public string $discoveryUrl,
        public ?string $issuer,
        public string $id,
        #[\SensitiveParameter]
        private string $secret,
        public ?string $audience,
        public string $scopes,
    ) {
    }

    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * The issuer's base address in a configured discovery address.
     *
     * `OIDC_DISCOVERY_URL` holds either the issuer
     * (`https://idp.example/realms/main`) or the full discovery address
     * (`https://idp.example/realms/main/.well-known/openid-configuration`).
     * Both name the same provider, so both give the same base: without
     * surrounding blanks, without the discovery path, without a trailing
     * slash. An empty address stays empty.
     */
    public static function issuerBase(string $url): string
    {
        $base = rtrim(trim($url), '/');
        if (str_ends_with($base, self::DISCOVERY_PATH)) {
            $base = rtrim(substr($base, 0, -\strlen(self::DISCOVERY_PATH)), '/');
        }

        return $base;
    }

    /** Where the provider describes itself (OpenID Connect Discovery 1.0). */
    public function discoveryEndpoint(): string
    {
        return self::issuerBase($this->discoveryUrl).self::DISCOVERY_PATH;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $visible = get_object_vars($this);
        $visible['secret'] = '' === $this->secret ? '' : '***';

        return $visible;
    }
}
