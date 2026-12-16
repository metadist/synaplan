<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Repository\UserRepository;
use App\Security\AccountActivitySubscriber;
use App\Security\ApiKeyScope;
use App\Security\CookieTokenAuthenticator;
use App\Security\OAuthBearerAuthenticator;
use App\Security\OidcBearerAuthenticator;
use App\Security\QueryTokenAuthenticator;
use App\Service\Auth\AccountActivityRecorder;
use App\Service\Auth\TokenService;
use App\Service\Client\ClientContextResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Which channel a call that a firewall authenticated counts as.
 */
final class AccountActivitySubscriberTest extends TestCase
{
    private const MOBILE_AGENT = 'Mozilla/5.0 (iPhone) Synaplan Mobile V4.2';

    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('calls')]
    public function testACallCountsAsTheChannelItCameThrough(string $path, array $attributes, string $userAgent, AccountActivityChannel $expected): void
    {
        $user = new User();
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())
            ->method('touchLastActive')
            ->with(self::identicalTo($user), $expected, self::greaterThanOrEqual(time()));

        $this->subscriber($users)->onLoginSuccess($this->event($user, $this->request($path, $attributes, $userAgent)));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, AccountActivityChannel}>
     */
    public static function calls(): iterable
    {
        yield 'web app session' => ['/api/v1/chats', [CookieTokenAuthenticator::SESSION_ATTRIBUTE => 'cookie'], 'Mozilla/5.0 Firefox/140.0', AccountActivityChannel::Web];
        yield 'mobile app session' => ['/api/v1/chats', [CookieTokenAuthenticator::SESSION_ATTRIBUTE => 'bearer'], self::MOBILE_AGENT, AccountActivityChannel::App];
        yield 'stream token of the web app' => ['/api/v1/messages/stream', [QueryTokenAuthenticator::USER_ID_ATTRIBUTE => 7], 'Mozilla/5.0', AccountActivityChannel::Web];
        yield 'api key' => ['/v1/chat/completions', ['api_key' => self::key(['api'])], 'curl/8.5', AccountActivityChannel::Api];
        yield 'api key sent by the mobile app' => ['/api/v1/chats', ['api_key' => self::key(['*'])], self::MOBILE_AGENT, AccountActivityChannel::Api];
        yield 'paired desktop' => ['/api/v1/desktop/jobs', ['api_key' => self::key(ApiKeyScope::pairingScopes())], 'SynaplanDesktop/1.4', AccountActivityChannel::Desktop];
        yield 'mcp with a desktop key' => ['/mcp', ['api_key' => self::key(ApiKeyScope::pairingScopes())], 'SynaplanDesktop/1.4', AccountActivityChannel::Mcp];
        yield 'mcp with a session' => ['/mcp', [CookieTokenAuthenticator::SESSION_ATTRIBUTE => 'cookie'], 'Mozilla/5.0', AccountActivityChannel::Mcp];
        yield 'connected cloud' => ['/api/v1/files', [OAuthBearerAuthenticator::SCOPES_ATTRIBUTE => ['files']], 'Nextcloud', AccountActivityChannel::Api];
        yield 'organisation token' => ['/api/v1/chats', [OidcBearerAuthenticator::CLAIMS_ATTRIBUTE => ['sub' => 'ada']], 'python-requests/2.32', AccountActivityChannel::Api];
        yield 'organisation token sent by the mobile app' => ['/api/v1/chats', [OidcBearerAuthenticator::CLAIMS_ATTRIBUTE => ['sub' => 'ada']], self::MOBILE_AGENT, AccountActivityChannel::App];
        yield 'path that only starts like mcp' => ['/mcpx', ['api_key' => self::key(['api'])], 'curl/8.5', AccountActivityChannel::Api];
    }

    public function testACallAnAdministratorMakesAsAnotherAccountIsNotThatAccountsActivity(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('touchLastActive');
        $request = $this->request('/api/v1/chats', [
            CookieTokenAuthenticator::SESSION_ATTRIBUTE => 'cookie',
            TokenService::IMPERSONATOR_ATTRIBUTE => 1,
        ], 'Mozilla/5.0');

        $this->subscriber($users)->onLoginSuccess($this->event(new User(), $request));
    }

    public function testAUserOfAnotherProviderIsLeftAlone(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('touchLastActive');

        $this->subscriber($users)->onLoginSuccess($this->event(new InMemoryUser('probe', null), $this->request('/api/v1/chats', [], 'Mozilla/5.0')));
    }

    public function testItListensToEverySuccessfulAuthentication(): void
    {
        self::assertSame([LoginSuccessEvent::class => 'onLoginSuccess'], AccountActivitySubscriber::getSubscribedEvents());
    }

    private function subscriber(UserRepository $users): AccountActivitySubscriber
    {
        return new AccountActivitySubscriber(new AccountActivityRecorder($users, new RequestStack(), new ClientContextResolver()));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function request(string $path, array $attributes, string $userAgent): Request
    {
        $request = Request::create($path, server: ['HTTP_USER_AGENT' => $userAgent]);
        $request->attributes->add($attributes);

        return $request;
    }

    private function event(UserInterface $user, Request $request): LoginSuccessEvent
    {
        return new LoginSuccessEvent(
            $this->createStub(AuthenticatorInterface::class),
            new SelfValidatingPassport(new UserBadge('7', static fn (): UserInterface => $user)),
            $this->createStub(TokenInterface::class),
            $request,
            null,
            'api',
        );
    }

    /**
     * @param list<string> $scopes
     */
    private static function key(array $scopes): ApiKey
    {
        return (new ApiKey())->setScopes($scopes);
    }
}
