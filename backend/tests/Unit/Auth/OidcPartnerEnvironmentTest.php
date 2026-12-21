<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Service\Auth\Provider\OidcPartnerEnvironment;
use App\Service\Auth\Provider\OidcProvider;
use App\Service\Auth\Provider\OidcProviders;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `OIDC_PARTNER_ISSUERS`: a broken entry is skipped with its reason and
 * never breaks the main provider or the other entries.
 */
final class OidcPartnerEnvironmentTest extends TestCase
{
    private const MAIN = 'https://login.example.test/realms/synaplan';
    private const SECRETS = [
        'OIDC_PARTNER_ACME_CLIENT_SECRET' => 'test-partner-acme-secret',
        'OIDC_PARTNER_BETA_CORP_CLIENT_SECRET' => 'test-partner-beta-secret',
    ];

    private TestHandler $log;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
    }

    public function testAValidListNamesEachPartnerWithItsDefaults(): void
    {
        $partners = $this->partners([
            ['slug' => 'acme', 'name' => 'ACME Cloud', 'issuer' => 'https://login.acme.example/realms/main', 'clientId' => 'synaplan', 'secretEnv' => 'OIDC_PARTNER_ACME_CLIENT_SECRET'],
            [
                'slug' => 'beta-corp',
                'name' => 'Beta Corp',
                'issuer' => 'https://login.beta.example/',
                'clientId' => 'synaplan-beta',
                'scopes' => 'email profile',
                'audience' => 'synaplan-api',
                'enabled' => false,
                'listed' => true,
                'provisioning' => false,
                'groupsClaim' => 'realm_access.roles',
                'managerRole' => 'synaplan-partner-admin',
                'managerClaim' => 'resource_access.{client_id}.roles',
            ],
        ]);

        self::assertCount(2, $partners);
        [$acme, $beta] = $partners;
        self::assertSame('partner/acme', $acme->key);
        self::assertSame('ACME Cloud', $acme->name);
        self::assertSame('https://login.acme.example/realms/main', $acme->client->issuer);
        self::assertSame('synaplan', $acme->client->id);
        self::assertSame('test-partner-acme-secret', $acme->client->secret());
        self::assertSame('synaplan', $acme->client->audience, 'The audience defaults to the client.');
        self::assertSame(OidcPartnerEnvironment::DEFAULT_SCOPES, $acme->client->scopes);
        self::assertTrue($acme->enabled);
        self::assertFalse($acme->listed);
        self::assertTrue($acme->provisioning);
        self::assertSame('', $acme->groupsClaim);
        self::assertFalse($acme->manager->isNamed(), 'Without a manager role, no token makes a partner manager.');
        self::assertSame(OidcProvider::SOURCE_ENV, $acme->source);

        self::assertSame('partner/beta-corp', $beta->key);
        self::assertSame('https://login.beta.example/', $beta->client->issuer, 'The issuer is kept exactly as written.');
        self::assertSame('test-partner-beta-secret', $beta->client->secret(), 'The secret comes from OIDC_PARTNER_BETA_CORP_CLIENT_SECRET.');
        self::assertSame('openid email profile', $beta->client->scopes, 'openid is added when missing.');
        self::assertSame('synaplan-api', $beta->client->audience);
        self::assertFalse($beta->enabled);
        self::assertTrue($beta->listed);
        self::assertFalse($beta->provisioning);
        self::assertSame('realm_access.roles', $beta->groupsClaim);
        self::assertSame('synaplan-partner-admin', $beta->manager->role);
        self::assertSame('resource_access.{client_id}.roles', $beta->manager->claimSpec());
        self::assertSame([], $this->log->getRecords());
    }

    public function testAPartnerPaysForItsPeopleOnlyWhenItsEntrySaysSo(): void
    {
        $base = ['name' => 'ACME Cloud', 'issuer' => 'https://login.acme.example/realms/main', 'clientId' => 'synaplan'];
        [$plain, $account, $paying] = $this->partners([
            ['slug' => 'acme'] + $base,
            ['slug' => 'beta-corp', 'payer' => 'account'] + $base,
            [
                'slug' => 'delta',
                'payer' => 'partner',
                'level' => 'CORE',
                'accountUrl' => ' https://portal.delta.example/account ',
                'levelClaim' => 'synaplan_level',
                'accountUrlClaim' => 'synaplan_account_url',
            ] + $base,
        ]);

        self::assertFalse($plain->plan->partnerPays);
        self::assertFalse($account->plan->partnerPays);
        self::assertTrue($paying->plan->partnerPays);
        self::assertSame('CORE', $paying->plan->level);
        self::assertSame('https://portal.delta.example/account', $paying->plan->accountUrl);
        self::assertSame('synaplan_level', $paying->plan->levelClaim);
        self::assertSame('synaplan_account_url', $paying->plan->accountUrlClaim);
        self::assertFalse($this->log->hasErrorRecords());
    }

    public function testAnHttpAccountAddressIsAcceptedOnlyInDevelopmentAndTests(): void
    {
        $entry = ['slug' => 'acme', 'name' => 'ACME', 'issuer' => 'https://login.acme.example/realms/main', 'clientId' => 'synaplan', 'payer' => 'partner', 'level' => 'EDU', 'accountUrl' => 'http://localhost:9000/account'];

        self::assertCount(1, $this->partners([$entry], 'dev'));
        self::assertCount(0, $this->partners([$entry], 'prod'));
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function brokenEntries(): iterable
    {
        $acme = ['slug' => 'acme', 'name' => 'ACME', 'issuer' => 'https://login.acme.example/realms/main', 'clientId' => 'synaplan'];

        yield 'not an object' => [['acme'], 'not an object'];
        yield 'an unknown field' => [['billing' => 'partner'] + $acme, 'unknown field: billing'];
        yield 'an unknown payer' => [['payer' => 'nobody'] + $acme, 'payer must be'];
        yield 'a paying partner without a level' => [['payer' => 'partner'] + $acme, 'payer "partner" needs a level'];
        yield 'a level nobody can buy' => [['payer' => 'partner', 'level' => 'ADMIN'] + $acme, 'payer "partner" needs a level'];
        yield 'a level in small letters' => [['payer' => 'partner', 'level' => 'edu'] + $acme, 'payer "partner" needs a level'];
        yield 'a level without a paying partner' => [['level' => 'EDU'] + $acme, 'level needs payer "partner"'];
        yield 'an account address without a paying partner' => [['payer' => 'account', 'accountUrl' => 'https://portal.acme.example/'] + $acme, 'accountUrl needs payer "partner"'];
        yield 'an http account address' => [['payer' => 'partner', 'level' => 'EDU', 'accountUrl' => 'http://portal.acme.example/'] + $acme, 'accountUrl must be an https URL'];
        yield 'an account address that is a script' => [['payer' => 'partner', 'level' => 'EDU', 'accountUrl' => 'javascript:alert(1)'] + $acme, 'accountUrl must be an https URL'];
        yield 'an account address with a user' => [['payer' => 'partner', 'level' => 'EDU', 'accountUrl' => 'https://user@portal.acme.example/'] + $acme, 'accountUrl must be an https URL'];
        yield 'an empty level claim' => [['payer' => 'partner', 'level' => 'EDU', 'levelClaim' => ' '] + $acme, 'levelClaim must be a non-empty string'];
        yield 'a level claim with a quote' => [['payer' => 'partner', 'level' => 'EDU', 'levelClaim' => 'plan"'] + $acme, 'levelClaim must be the name of a claim'];
        yield 'an address claim that is not text' => [['payer' => 'partner', 'level' => 'EDU', 'accountUrlClaim' => true] + $acme, 'accountUrlClaim must be a non-empty string'];
        yield 'a slug in capitals' => [['slug' => 'ACME'] + $acme, 'slug must be'];
        yield 'a slug with a slash' => [['slug' => 'acme/x'] + $acme, 'slug must be'];
        yield 'a slug ending in a hyphen' => [['slug' => 'acme-'] + $acme, 'slug must be'];
        yield 'a reserved slug' => [['slug' => 'keycloak'] + $acme, 'slug is reserved'];
        yield 'no name' => [['name' => ' '] + $acme, 'name is required'];
        yield 'a long name' => [['name' => str_repeat('n', 81)] + $acme, 'name is required'];
        yield 'an http issuer' => [['issuer' => 'http://login.acme.example/realms/main'] + $acme, 'issuer must be an https URL'];
        yield 'an issuer with a query' => [['issuer' => 'https://login.acme.example/realms/main?x=1'] + $acme, 'issuer must be'];
        yield 'an issuer with a user' => [['issuer' => 'https://user@login.acme.example/realms/main'] + $acme, 'issuer must be'];
        yield 'a discovery address as issuer' => [['issuer' => 'https://login.acme.example/realms/main/.well-known/openid-configuration'] + $acme, 'issuer must be the issuer itself, without /.well-known/openid-configuration'];
        yield 'a discovery address with a slash' => [['issuer' => 'https://login.acme.example/realms/main/.well-known/openid-configuration/'] + $acme, 'issuer must be the issuer itself'];
        yield 'no client' => [['clientId' => ''] + $acme, 'clientId is required'];
        yield 'another secret variable' => [['secretEnv' => 'OIDC_CLIENT_SECRET'] + $acme, 'secretEnv must be OIDC_PARTNER_ACME_CLIENT_SECRET'];
        yield 'a flag as text' => [['enabled' => 'true'] + $acme, 'enabled must be true or false'];
        yield 'empty scopes' => [['scopes' => ''] + $acme, 'scopes must be a non-empty string'];
        yield 'scopes with a quote' => [['scopes' => 'openid "email"'] + $acme, 'scopes must be scope names'];
        yield 'a groups claim with a quote' => [['groupsClaim' => 'groups"'] + $acme, 'groupsClaim must be'];
        yield 'a manager role with a space' => [['managerRole' => 'partner admin'] + $acme, 'managerRole must be'];
        yield 'a manager role that is not text' => [['managerRole' => true] + $acme, 'managerRole must be'];
        yield 'a long manager role' => [['managerRole' => str_repeat('r', 65)] + $acme, 'managerRole must be'];
        yield 'a manager claim with a quote' => [['managerRole' => 'boss', 'managerClaim' => 'roles"'] + $acme, 'managerClaim must be'];
        yield 'a manager claim without a role' => [['managerClaim' => 'roles'] + $acme, 'managerClaim needs a managerRole'];
    }

    /**
     * @param array<mixed> $broken
     */
    #[DataProvider('brokenEntries')]
    public function testEachRuleRefusesItsEntryAndKeepsTheOthers(array $broken, string $reason): void
    {
        $partners = $this->partners([
            $broken,
            ['slug' => 'beta-corp', 'name' => 'Beta', 'issuer' => 'https://login.beta.example/realms/main', 'clientId' => 'synaplan'],
        ]);

        self::assertSame(['partner/beta-corp'], array_map(static fn (OidcProvider $partner): string => $partner->key, $partners));
        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('OIDC partner entry refused', $records[0]->message);
        self::assertStringContainsString($reason, (string) $records[0]->context['reason']);
    }

    public function testAPartnerWithoutItsSecretIsRefused(): void
    {
        $partners = $this->partners([
            ['slug' => 'gamma', 'name' => 'Gamma', 'issuer' => 'https://login.gamma.example/realms/main', 'clientId' => 'synaplan'],
        ]);

        self::assertSame([], $partners);
        self::assertTrue($this->log->hasErrorThatContains('OIDC partner entry refused'));
        self::assertSame('OIDC_PARTNER_GAMMA_CLIENT_SECRET is empty', $this->log->getRecords()[0]->context['reason']);
    }

    public function testASlugNamedTwiceKeepsTheFirstEntry(): void
    {
        $partners = $this->partners([
            ['slug' => 'acme', 'name' => 'First', 'issuer' => 'https://login.acme.example/realms/main', 'clientId' => 'synaplan'],
            ['slug' => 'acme', 'name' => 'Second', 'issuer' => 'https://login.acme-two.example/realms/main', 'clientId' => 'synaplan'],
        ]);

        self::assertSame(['First'], array_map(static fn (OidcProvider $partner): string => $partner->name, $partners));
        self::assertTrue($this->log->hasErrorThatContains('OIDC partner entry refused'));
    }

    public function testHttpIssuersAreAcceptedOnlyInDevelopmentAndTests(): void
    {
        $entry = [['slug' => 'acme', 'name' => 'ACME', 'issuer' => 'http://localhost:8080/realms/alpha', 'clientId' => 'synaplan']];

        self::assertCount(1, $this->partners($entry, 'dev'));
        self::assertCount(1, $this->partners($entry, 'test'));
        self::assertSame([], $this->partners($entry, 'prod'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'not JSON' => ['[{"slug": "acme",'];
        yield 'an object, not a list' => ['{"slug": "acme"}'];
        yield 'a string' => ['"acme"'];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableVariableNamesNoPartnerAndKeepsTheMainProvider(string $raw): void
    {
        $source = new OidcPartnerEnvironment($raw, 'prod', new Logger('test', [$this->log]), self::secrets(...));
        $providers = new OidcProviders(self::MAIN, 'synaplan-app', 'test-main-secret', '', 'openid', [$source]);

        self::assertSame([], $providers->partners());
        self::assertNotNull($providers->main());
        self::assertCount(1, $this->log->getRecords());
    }

    public function testAnEmptyVariableNamesNoPartnerAndLogsNothing(): void
    {
        self::assertSame([], $this->partners(null));
        self::assertSame([], $this->log->getRecords());
    }

    public function testAPartnerWithTheMainIssuerIsSkippedByTheRegistry(): void
    {
        $source = $this->source([
            ['slug' => 'acme', 'name' => 'ACME', 'issuer' => self::MAIN, 'clientId' => 'synaplan'],
            ['slug' => 'beta-corp', 'name' => 'Beta', 'issuer' => 'https://login.beta.example/realms/main', 'clientId' => 'synaplan'],
        ]);
        $providers = new OidcProviders(self::MAIN, 'synaplan-app', 'test-main-secret', '', 'openid', [$source], new Logger('test', [$this->log]));

        self::assertNull($providers->get('partner/acme'));
        self::assertNotNull($providers->get('partner/beta-corp'));
        self::assertTrue($this->log->hasErrorThatContains('its issuer belongs to another provider'));
    }

    public function testNoLogLineCarriesASecret(): void
    {
        $this->partners([
            ['slug' => 'acme', 'name' => 'ACME', 'issuer' => 'http://insecure.example', 'clientId' => 'synaplan'],
            ['slug' => 'beta-corp', 'name' => 'Beta', 'issuer' => 'https://login.beta.example/realms/main', 'clientId' => 'synaplan', 'secretEnv' => 'OIDC_CLIENT_SECRET'],
            ['slug' => 'acme', 'name' => 'ACME', 'issuer' => 'https://login.acme.example/realms/main', 'clientId' => 'synaplan', 'unknown' => 'x'],
        ]);

        self::assertCount(3, $this->log->getRecords());
        $logged = json_encode(array_map(static fn ($record): array => [$record->message, $record->context], $this->log->getRecords()), JSON_THROW_ON_ERROR);
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $logged);
        }
    }

    public function testTheSecretVariableIsTheSlugInCapitals(): void
    {
        self::assertSame('OIDC_PARTNER_ACME_CLIENT_SECRET', OidcPartnerEnvironment::secretVariable('acme'));
        self::assertSame('OIDC_PARTNER_BETA_CORP_CLIENT_SECRET', OidcPartnerEnvironment::secretVariable('beta-corp'));
    }

    /**
     * @param list<mixed>|null $entries null for an unset variable
     *
     * @return list<OidcProvider>
     */
    private function partners(?array $entries, string $appEnv = 'prod'): array
    {
        return $this->source($entries, $appEnv)->partners();
    }

    /**
     * @param list<mixed>|null $entries
     */
    private function source(?array $entries, string $appEnv = 'prod'): OidcPartnerEnvironment
    {
        return new OidcPartnerEnvironment(
            null === $entries ? '' : json_encode($entries, JSON_THROW_ON_ERROR),
            $appEnv,
            new Logger('test', [$this->log]),
            self::secrets(...),
        );
    }

    private static function secrets(string $name): string
    {
        return self::SECRETS[$name] ?? ('OIDC_PARTNER_GAMMA_CLIENT_SECRET' === $name ? '' : 'test-partner-other-secret');
    }
}
