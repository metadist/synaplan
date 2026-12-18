<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\Provider\OidcDiscovery;
use App\Service\Auth\Provider\OidcPartnerSource;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use App\Tests\Support\OidcProvidersFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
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

    public function testAPartnerMayNotShareAnIssuerWithAnotherProvider(): void
    {
        $logger = $this->recordingLogger();
        $providers = new OidcProviders(self::MAIN, 'synaplan-app', '', '', '', [$this->source(
            OidcProvider::partner('copycat', 'Copycat', self::MAIN.'/', 'synaplan', 'test-secret'),
            $this->acme(),
            OidcProvider::partner('twin', 'Twin', self::ACME, 'other', 'test-secret'),
        )], $logger);

        self::assertNull($providers->get('partner/copycat'), 'The main provider already has this issuer.');
        self::assertNotNull($providers->get('partner/acme'));
        self::assertNull($providers->get('partner/twin'), 'An earlier partner already has this issuer.');
        self::assertCount(2, $logger->lines);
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

    public function testIssuersAreComparedWithoutTheDiscoveryPathOrATrailingSlash(): void
    {
        self::assertSame(self::MAIN, OidcProviders::issuerOf(self::MAIN.'/'));
        self::assertSame(self::MAIN, OidcProviders::issuerOf(self::MAIN.'/.well-known/openid-configuration'));
        self::assertSame(self::MAIN, OidcProviders::issuerOf(' '.self::MAIN.' '));
    }

    public function testADiscoveryDocumentThatNamesAnotherIssuerIsRefusedForAPartner(): void
    {
        $discovery = new OidcDiscovery(new MockHttpClient([
            new MockResponse((string) json_encode(['issuer' => 'https://evil.example/realms/main'])),
        ]), new NullLogger());

        $this->expectException(\UnexpectedValueException::class);
        $discovery->document($this->acme());
    }

    public function testTheDiscoveryDocumentIsReadOncePerProvider(): void
    {
        $calls = 0;
        $discovery = new OidcDiscovery(new MockHttpClient(function (string $method, string $url) use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse((string) json_encode([
                'issuer' => str_starts_with($url, self::ACME) ? self::ACME : self::MAIN,
            ]));
        }), new NullLogger());
        $providers = OidcProvidersFixture::withPartners(self::MAIN, $this->acme());

        $main = $discovery->document($providers->get('keycloak') ?? self::fail('no main provider'));
        $acme = $discovery->document($providers->get('partner/acme') ?? self::fail('no partner'));
        $discovery->document($providers->get('partner/acme') ?? self::fail('no partner'));

        self::assertSame(self::MAIN, $main['issuer']);
        self::assertSame(self::ACME, $acme['issuer']);
        self::assertSame(2, $calls);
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

    private function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
    }
}
