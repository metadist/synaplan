<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * `GET /api/v1/oidc/discovery` names the issuer and its one discovery
 * document, whichever form `OIDC_DISCOVERY_URL` was written in.
 */
final class OidcDiscoveryRouteTest extends WebTestCase
{
    private const ISSUER = 'https://idp.example.test/realms/main';

    private ?string $configured = null;

    protected function setUp(): void
    {
        parent::setUp();
        $value = $_ENV['OIDC_DISCOVERY_URL'] ?? null;
        $this->configured = is_string($value) ? $value : null;
    }

    protected function tearDown(): void
    {
        if (null === $this->configured) {
            unset($_ENV['OIDC_DISCOVERY_URL']);
        } else {
            $_ENV['OIDC_DISCOVERY_URL'] = $this->configured;
        }
        parent::tearDown();
    }

    public function testTheIssuerFormNamesTheDocumentBelowIt(): void
    {
        $body = $this->discovery(self::ISSUER);

        self::assertSame(self::ISSUER, $body['issuer']);
        self::assertSame(self::ISSUER.'/.well-known/openid-configuration', $body['discovery_url']);
    }

    public function testTheFullDiscoveryAddressIsNotExtendedTwice(): void
    {
        $body = $this->discovery(self::ISSUER.'/.well-known/openid-configuration');

        self::assertSame(self::ISSUER, $body['issuer']);
        self::assertSame(self::ISSUER.'/.well-known/openid-configuration', $body['discovery_url']);
    }

    public function testABlankAddressMeansNoProvider(): void
    {
        $client = static::createClient();
        $_ENV['OIDC_DISCOVERY_URL'] = '  ';

        $client->request('GET', '/api/v1/oidc/discovery');

        self::assertResponseStatusCodeSame(503);
    }

    /**
     * @return array<string, mixed>
     */
    private function discovery(string $configured): array
    {
        $client = static::createClient();
        $_ENV['OIDC_DISCOVERY_URL'] = $configured;

        $client->request('GET', '/api/v1/oidc/discovery');

        self::assertResponseIsSuccessful();
        $body = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertIsArray($body);
        self::assertTrue($body['success']);

        return $body;
    }
}
