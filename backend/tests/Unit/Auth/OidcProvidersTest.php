<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcPartnerSource;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Tests\Support\OidcProvidersFixture;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The registry answers "which provider, with which client" for every key.
 */
final class OidcProvidersTest extends TestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';
    private const ACME = 'https://login.acme.example/realms/main';

    public function testTheMainProviderComesFromTheOidcVariables(): void
    {
        $providers = new OidcProviders(self::MAIN, 'synaplan-app', 'test-main-secret', '', 'openid email');

        $main = $providers->get('keycloak');
        self::assertNotNull($main);
        self::assertSame($main, $providers->main());
        self::assertTrue($main->isMain());
        self::assertNull($main->slug);
        self::assertSame(self::MAIN, $main->client->discoveryUrl);
        self::assertSame(self::MAIN.'/.well-known/openid-configuration', $main->client->discoveryEndpoint());
        self::assertNull($main->client->issuer, 'The main provider takes the issuer its discovery document names.');
        self::assertSame('synaplan-app', $main->client->id);
        self::assertSame('test-main-secret', $main->client->secret());
        self::assertSame('openid email', $main->client->scopes);
    }

    public function testTheMainAudienceIsTheBearerAudienceThenTheClientIdThenNone(): void
    {
        self::assertSame('synaplan', (new OidcProviders(self::MAIN, 'synaplan-app', '', 'synaplan', ''))->main()?->client->audience);
        self::assertSame('synaplan-app', (new OidcProviders(self::MAIN, 'synaplan-app', '', '', ''))->main()?->client->audience);
        self::assertNull((new OidcProviders(self::MAIN, '', '', '', ''))->main()?->client->audience);
    }

    public function testAnInstallThatOnlyAcceptsBearerTokensKeepsItsProviderWithoutAClient(): void
    {
        $main = (new OidcProviders(self::MAIN, '', '', 'synaplan', ''))->main();

        self::assertNotNull($main);
        self::assertSame('', $main->client->id);
        self::assertSame('synaplan', $main->client->audience);
    }

    public function testThereIsNoMainProviderWithoutADiscoveryAddress(): void
    {
        $providers = OidcProvidersFixture::none();

        self::assertNull($providers->main());
        self::assertNull($providers->get('keycloak'));
        self::assertSame([], $providers->partners());
    }

    public function testAnUnknownKeyNamesNoProvider(): void
    {
        $providers = OidcProvidersFixture::withPartners(self::MAIN, $this->acme());

        self::assertNull($providers->get('google'));
        self::assertNull($providers->get('partner/unknown'));
        self::assertNull($providers->get('partner/'));
        self::assertNull($providers->get('acme'));
        self::assertNull($providers->get(''));
    }

    public function testAPartnerIsFoundByItsKeyWhileItIsOn(): void
    {
        $providers = OidcProvidersFixture::withPartners(
            self::MAIN,
            $this->acme(),
            OidcProvider::partner('beta', 'Beta', 'https://login.beta.example/realms/main', 'synaplan', 'test-beta-secret', enabled: false),
        );

        $acme = $providers->get('partner/acme');
        self::assertNotNull($acme);
        self::assertFalse($acme->isMain());
        self::assertSame('acme', $acme->slug);
        self::assertSame(self::ACME, $acme->client->issuer);
        self::assertSame('synaplan', $acme->client->audience, 'Without an audience of its own, a token has to name the client.');

        self::assertNull($providers->get('partner/beta'), 'A partner that is off resolves to nothing.');
        self::assertSame(['partner/acme', 'partner/beta'], array_map(static fn (OidcProvider $p): string => $p->key, $providers->partners()));
        self::assertSame(['partner/acme'], array_map(static fn (OidcProvider $p): string => $p->key, $providers->enabledPartners()));
    }

    public function testThePartnerOfTheFirstSourceWinsPerSlug(): void
    {
        $first = $this->source($this->acme(name: 'ACME from the environment'));
        $second = $this->source($this->acme(name: 'ACME from the admin'));

        $providers = new OidcProviders(self::MAIN, 'synaplan-app', '', '', '', [$first, $second]);

        self::assertSame('ACME from the environment', $providers->get('partner/acme')?->name);
        self::assertCount(1, $providers->partners());
    }

    public function testAKeyStaysWithTheFirstSourceWhenItsEntryIsRefusedOrOff(): void
    {
        $first = $this->source(
            OidcProvider::partner('copycat', 'Copycat', self::MAIN, 'synaplan', 'test-secret'),
            OidcProvider::partner('quiet', 'Quiet', 'https://login.quiet.example/realms/main', 'synaplan', 'test-secret', enabled: false),
        );
        $second = $this->source(
            OidcProvider::partner('copycat', 'Copycat elsewhere', 'https://login.copycat.example/realms/main', 'synaplan', 'test-secret'),
            OidcProvider::partner('quiet', 'Quiet elsewhere', 'https://login.quiet-two.example/realms/main', 'synaplan', 'test-secret'),
        );

        $providers = new OidcProviders(self::MAIN, 'synaplan-app', '', '', '', [$first, $second]);

        self::assertNull($providers->get('partner/copycat'), 'The first source refused this key; a later one does not take it.');
        self::assertNull($providers->get('partner/quiet'), 'The first source turned this key off; a later one does not turn it on.');
        self::assertSame(['Quiet'], array_map(static fn (OidcProvider $partner): string => $partner->name, $providers->partners()));
    }

    public function testAPartnerMayNotShareAnIssuerWithAnotherProvider(): void
    {
        $log = new TestHandler();
        $providers = new OidcProviders(self::MAIN, 'synaplan-app', '', '', '', [$this->source(
            OidcProvider::partner('copycat', 'Copycat', self::MAIN.'/', 'synaplan', 'test-secret'),
            $this->acme(),
            OidcProvider::partner('twin', 'Twin', self::ACME, 'other', 'test-secret'),
            OidcProvider::partner('shouty', 'Shouty', 'https://login.acme.example/realms/MAIN', 'other', 'test-secret'),
        )], new Logger('test', [$log]));

        self::assertNull($providers->get('partner/copycat'), 'The main provider already has this issuer.');
        self::assertNotNull($providers->get('partner/acme'));
        self::assertNull($providers->get('partner/twin'), 'An earlier partner already has this issuer.');
        self::assertNull($providers->get('partner/shouty'), 'Identities and groups key the issuer without case.');
        self::assertCount(3, $log->getRecords());
    }

    public function testAPartnerMayNotHaveAnIssuerThatDiffersFromAnotherOnlyInAccents(): void
    {
        $log = new TestHandler();
        $providers = new OidcProviders(self::MAIN, 'synaplan-app', '', '', '', [$this->source(
            OidcProvider::partner('accented', 'Accented', 'https://login.example.test/realms/synaplán', 'synaplan', 'test-secret'),
            $this->acme(),
            OidcProvider::partner('twin', 'Twin', 'https://login.acme.example/realms/maín', 'other', 'test-secret'),
        )], new Logger('test', [$log]));

        self::assertNull($providers->get('partner/accented'), 'Identities and groups key the issuer without accents.');
        self::assertNotNull($providers->get('partner/acme'));
        self::assertNull($providers->get('partner/twin'));
        self::assertCount(2, $log->getRecords());
    }

    public function testAFailingSourceLeavesTheMainProviderAndTheOtherSources(): void
    {
        $broken = new class implements OidcPartnerSource {
            public function partners(): array
            {
                throw new \RuntimeException('unreadable');
            }
        };

        $providers = new OidcProviders(self::MAIN, 'synaplan-app', '', '', '', [$broken, $this->source($this->acme())], new NullLogger());

        self::assertNotNull($providers->main());
        self::assertNotNull($providers->get('partner/acme'));
    }

    public function testTheSecretStaysOutOfDebugOutput(): void
    {
        $acme = $this->acme();

        self::assertStringNotContainsString('test-acme-secret', print_r($acme, true));
        self::assertStringNotContainsString('test-acme-secret', var_export($acme->client->__debugInfo(), true));
        self::assertSame('test-acme-secret', $acme->client->secret());
    }

    public function testIssuersAreComparedWithoutTheDiscoveryPathATrailingSlashOrCase(): void
    {
        self::assertSame(self::MAIN, OidcProviders::issuerOf(self::MAIN.'/'));
        self::assertSame(self::MAIN, OidcProviders::issuerOf(self::MAIN.'/.well-known/openid-configuration'));
        self::assertSame(self::MAIN, OidcProviders::issuerOf(' '.self::MAIN.' '));
        self::assertSame(self::MAIN, OidcProviders::issuerOf('https://Login.Example.test/realms/Synaplan'));
    }

    public function testIssuersAreComparedAsTheDatabaseKeysCompareThem(): void
    {
        self::assertSame(OidcProviders::issuerOf('https://login.example.test/realms/cafe'), OidcProviders::issuerOf('https://login.example.test/realms/Café'));
        self::assertSame(OidcProviders::issuerOf('https://login.example.test/realms/strasse'), OidcProviders::issuerOf('https://login.example.test/realms/Straße'));
        self::assertSame(OidcProviders::issuerOf('https://login.example.test/realms/fi'), OidcProviders::issuerOf('https://login.example.test/realms/ﬁ'));
        self::assertSame(OidcProviders::issuerOf('https://login.example.test/realms/x'), OidcProviders::issuerOf('https://login.example.test/realms/ｘ'));
        // Letters of their own stay apart, as `utf8mb4_unicode_ci` keeps them.
        self::assertNotSame(OidcProviders::issuerOf('https://login.example.test/realms/ost'), OidcProviders::issuerOf('https://login.example.test/realms/øst'));
    }

    public function testADiscoveryDocumentThatNamesAnotherIssuerIsRefusedForAPartner(): void
    {
        $discovery = $this->discovery(OidcProvidersFixture::none(), [
            self::ACME => 'https://evil.example/realms/main',
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $discovery->document($this->acme());
    }

    public function testAPartnerIssuerMustMatchItsDocumentExactly(): void
    {
        $discovery = $this->discovery(OidcProvidersFixture::none(), [
            self::ACME => self::ACME.'/',
        ]);

        $this->expectException(\UnexpectedValueException::class);
        $discovery->document($this->acme());
    }

    public function testAPartnerIsRefusedWhenTheMainDocumentNamesItsIssuer(): void
    {
        $alias = 'https://sso-alias.example.test/realms/acme';
        $providers = OidcProvidersFixture::withPartners($alias, $this->acme());
        $acme = $providers->get('partner/acme');
        self::assertNotNull($acme, 'The registry only sees two different addresses.');

        $log = new TestHandler();
        $discovery = $this->discovery($providers, [$alias => self::ACME, self::ACME => self::ACME], $log);

        try {
            $discovery->document($acme);
            self::fail('A partner may not share the issuer the main document names.');
        } catch (\UnexpectedValueException) {
        }
        self::assertTrue($log->hasErrorThatContains('the main provider already has its issuer'));
        $main = $providers->main();
        self::assertNotNull($main);
        self::assertSame(self::ACME, $discovery->document($main)['issuer'], 'The main provider keeps working.');
    }

    public function testAPartnerIsRefusedWhileTheMainDocumentCannotBeRead(): void
    {
        $providers = OidcProvidersFixture::withPartners(self::MAIN, $this->acme());
        $acme = $providers->get('partner/acme');
        self::assertNotNull($acme);
        $discovery = $this->discovery($providers, [self::ACME => self::ACME]);

        $this->expectException(\Throwable::class);
        $discovery->document($acme);
    }

    public function testTheMainProviderMayBeConfiguredWithItsFullDiscoveryAddress(): void
    {
        $providers = OidcProvidersFixture::withPartners(self::MAIN.'/.well-known/openid-configuration', $this->acme());
        $main = $providers->main();
        $acme = $providers->get('partner/acme');
        self::assertNotNull($main);
        self::assertNotNull($acme);
        self::assertSame(self::MAIN.'/.well-known/openid-configuration', $main->client->discoveryEndpoint());
        $discovery = $this->discovery($providers, [self::MAIN => self::MAIN, self::ACME => self::ACME]);

        self::assertSame(self::ACME, $discovery->document($acme)['issuer'], 'A partner sign-in checks the main document at its one address.');
        self::assertSame(self::MAIN, $discovery->document($main)['issuer']);
    }

    public function testTheDiscoveryDocumentIsReadOncePerProvider(): void
    {
        $providers = OidcProvidersFixture::withPartners(self::MAIN, $this->acme());
        $main = $providers->main();
        $acme = $providers->get('partner/acme');
        self::assertNotNull($main);
        self::assertNotNull($acme);
        $calls = 0;
        $discovery = $this->discovery($providers, [self::MAIN => self::MAIN, self::ACME => self::ACME], null, $calls);

        $acmeDocument = $discovery->document($acme);
        $discovery->document($acme);
        $mainDocument = $discovery->document($main);

        self::assertSame(self::MAIN, $mainDocument['issuer']);
        self::assertSame(self::ACME, $acmeDocument['issuer']);
        self::assertSame(2, $calls, 'The partner check reads the main document once, for both.');
    }

    /**
     * @param array<string, string> $issuers the issuer each discovery address names; any other address fails
     */
    private function discovery(OidcProviders $providers, array $issuers, ?TestHandler $log = null, int &$calls = 0): OidcDiscovery
    {
        $http = new MockHttpClient(static function (string $method, string $url) use ($issuers, &$calls): MockResponse {
            ++$calls;
            foreach ($issuers as $address => $issuer) {
                if ($url === $address.'/.well-known/openid-configuration') {
                    return new MockResponse((string) json_encode([
                        'issuer' => $issuer,
                        'authorization_endpoint' => $issuer.'/protocol/openid-connect/auth',
                        'token_endpoint' => $issuer.'/protocol/openid-connect/token',
                        'jwks_uri' => $issuer.'/protocol/openid-connect/certs',
                    ]));
                }
            }

            return new MockResponse('', ['http_code' => 503]);
        });

        return new OidcDiscovery($http, null === $log ? new NullLogger() : new Logger('test', [$log]), $providers);
    }

    private function acme(string $name = 'ACME'): OidcProvider
    {
        return OidcProvider::partner('acme', $name, self::ACME, 'synaplan', 'test-acme-secret');
    }

    private function source(OidcProvider ...$partners): OidcPartnerSource
    {
        return new class(array_values($partners)) implements OidcPartnerSource {
            /** @param list<OidcProvider> $partners */
            public function __construct(private readonly array $partners)
            {
            }

            public function partners(): array
            {
                return $this->partners;
            }
        };
    }
}
