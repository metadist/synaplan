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
    /**
     * @param string      $discoveryUrl the issuer's base address; the discovery document is read below it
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

    /** Where the provider describes itself (OpenID Connect Discovery 1.0). */
    public function discoveryEndpoint(): string
    {
        return rtrim($this->discoveryUrl, '/').'/.well-known/openid-configuration';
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
