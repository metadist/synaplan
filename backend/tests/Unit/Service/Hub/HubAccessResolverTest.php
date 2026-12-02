<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Entity\ApiKey;
use App\Security\OAuthBearerAuthenticator;
use App\Security\OidcBearerAuthenticator;
use App\Service\Hub\HubAccess;
use App\Service\Hub\HubAccessResolver;
use App\Service\Tool\SideEffect;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class HubAccessResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, bool, bool, bool}>
     */
    public static function keys(): iterable
    {
        yield 'a legacy key with no scopes' => [[], false, false, false];
        yield 'a legacy webhook key' => [['webhooks:*'], false, false, false];
        yield 'a desktop key' => [['desktop:*'], false, false, false];
        yield 'hub read only' => [['hub:read'], true, false, true];
        yield 'hub write implies read' => [['hub:write'], true, true, true];
        yield 'hub with another scope' => [['hub:read', 'desktop:mcp'], true, false, false];
        yield 'everything' => [['*'], true, true, false];
    }

    /**
     * @param list<string> $scopes
     */
    #[DataProvider('keys')]
    public function testAKeyReachesTheHubOnlyWithAnExplicitScope(array $scopes, bool $read, bool $write, bool $onlyHub): void
    {
        $key = new ApiKey();
        $key->setScopes($scopes);
        (new \ReflectionProperty($key, 'id'))->setValue($key, 12);
        $request = new Request();
        $request->attributes->set('api_key', $key);

        $access = (new HubAccessResolver())->resolve($request, HubAccess::VIA_MCP);

        self::assertSame([$read, $write, $onlyHub], [$access->read, $access->write, $access->onlyHub]);
        self::assertSame('api_key:12', $access->client);
        self::assertSame(HubAccess::VIA_MCP, $access->via);
        self::assertFalse((new HubAccessResolver())->isBrowserSession($request));
    }

    public function testAnAccessTokenCarriesTheScopesThePersonAllowed(): void
    {
        $request = new Request();
        $request->attributes->set(OAuthBearerAuthenticator::SCOPES_ATTRIBUTE, ['files', 'chat']);
        $request->attributes->set(OAuthBearerAuthenticator::CLIENT_ATTRIBUTE, 'nextcloud-1');
        $cloud = (new HubAccessResolver())->resolve($request, HubAccess::VIA_API);

        self::assertFalse($cloud->any(), 'a cloud token never reaches the hub without a hub scope');
        self::assertSame('oauth:nextcloud-1', $cloud->client);

        $request->attributes->set(OAuthBearerAuthenticator::SCOPES_ATTRIBUTE, ['hub:read']);
        self::assertTrue((new HubAccessResolver())->resolve($request, HubAccess::VIA_API)->read);
    }

    public function testATokenIssuedForSynaplanAndTheBrowserSessionAreThePerson(): void
    {
        $bearer = new Request();
        $bearer->attributes->set(OidcBearerAuthenticator::CLAIMS_ATTRIBUTE, ['sub' => 'a', 'azp' => 'synaplan-app']);
        $oidc = (new HubAccessResolver())->resolve($bearer, HubAccess::VIA_MCP);
        $session = (new HubAccessResolver())->resolve(new Request(), HubAccess::VIA_API);

        self::assertSame([true, true, 'oidc:synaplan-app'], [$oidc->read, $oidc->write, $oidc->client]);
        self::assertSame([true, true, 'session'], [$session->read, $session->write, $session->client]);
        self::assertFalse((new HubAccessResolver())->isBrowserSession($bearer));
        self::assertTrue((new HubAccessResolver())->isBrowserSession(new Request()));
    }

    public function testReadReachesOnlyReads(): void
    {
        $read = new HubAccess(true, false, HubAccess::VIA_API, 'api_key:1');

        self::assertTrue($read->reaches(SideEffect::Read));
        self::assertFalse($read->reaches(SideEffect::Write));
        self::assertFalse($read->reaches(SideEffect::Destructive));
        self::assertTrue((new HubAccess(true, true, HubAccess::VIA_API, 'session'))->reaches(SideEffect::Destructive));
    }
}
