<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\Provider\OidcClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `OIDC_DISCOVERY_URL` names the provider either by its issuer or by its
 * full discovery address. Both forms must lead to the one discovery
 * document.
 */
final class OidcClientTest extends TestCase
{
    private const ISSUER = 'https://idp.example.test/realms/main';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function configuredAddresses(): iterable
    {
        yield 'the issuer' => [self::ISSUER, self::ISSUER];
        yield 'the issuer with a trailing slash' => [self::ISSUER.'/', self::ISSUER];
        yield 'the full discovery address' => [self::ISSUER.'/.well-known/openid-configuration', self::ISSUER];
        yield 'the discovery address with a trailing slash' => [self::ISSUER.'/.well-known/openid-configuration/', self::ISSUER];
        yield 'blanks around the discovery address' => ['  '.self::ISSUER."/.well-known/openid-configuration \n", self::ISSUER];
        yield 'a host without a path' => ['https://idp.example.test/.well-known/openid-configuration', 'https://idp.example.test'];
    }

    #[DataProvider('configuredAddresses')]
    public function testEitherFormGivesTheIssuerBase(string $configured, string $base): void
    {
        self::assertSame($base, OidcClient::issuerBase($configured));
    }

    #[DataProvider('configuredAddresses')]
    public function testTheDiscoveryDocumentIsReadOnceBelowTheIssuer(string $configured, string $base): void
    {
        $client = new OidcClient($configured, null, 'synaplan', '', null, 'openid');

        self::assertSame($base.'/.well-known/openid-configuration', $client->discoveryEndpoint());
    }

    public function testAnEmptyAddressStaysEmpty(): void
    {
        self::assertSame('', OidcClient::issuerBase(''));
        self::assertSame('', OidcClient::issuerBase('  /  '));
    }

    public function testOnlyATrailingDiscoveryPathIsRemoved(): void
    {
        $address = 'https://idp.example.test/.well-known/openid-configuration/tenants/main';

        self::assertSame($address, OidcClient::issuerBase($address));
    }
}
