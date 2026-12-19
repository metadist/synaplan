<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Entity\User;
use App\Service\Auth\OidcAccessDenialReason;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcRequestToken;
use App\Service\Auth\OidcTokenService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The identity provider token of the running request: handed out only for
 * the person it belongs to, renewed at most once, absent everywhere else.
 */
final class OidcRequestTokenTest extends TestCase
{
    private const USER_ID = 7;

    public function testThereIsNoTokenOutsideARequest(): void
    {
        $oidc = $this->createMock(OidcTokenService::class);
        $oidc->expects(self::never())->method('getUserFromOidcToken');
        $oidc->expects(self::never())->method('refreshOidcTokens');

        self::assertNull((new OidcRequestToken(new RequestStack(), $oidc))->accessTokenFor(self::USER_ID));
    }

    public function testThereIsNoTokenWithoutOidcCookies(): void
    {
        $oidc = $this->createMock(OidcTokenService::class);
        $oidc->expects(self::never())->method('getUserFromOidcToken');
        $oidc->expects(self::never())->method('refreshOidcTokens');

        // Signed in another way: only the app cookie is there.
        self::assertNull($this->tokens($oidc, ['access_token' => 'app-token'])->accessTokenFor(self::USER_ID));
    }

    public function testTheCookieTokenOfThePersonIsHandedOutAndCheckedOnce(): void
    {
        $token = self::jwt(time() + 300);
        $oidc = $this->createMock(OidcTokenService::class);
        $oidc->expects(self::once())->method('getUserFromOidcToken')->with($token, 'keycloak')->willReturn($this->user(self::USER_ID));
        $oidc->expects(self::never())->method('refreshOidcTokens');
        $tokens = $this->tokens($oidc, ['oidc_access_token' => $token, 'oidc_provider' => 'keycloak']);

        $first = $tokens->accessTokenFor(self::USER_ID);
        $second = $tokens->accessTokenFor(self::USER_ID);

        self::assertSame([$token, $token], [$first, $second]);
    }

    public function testATokenOfSomeoneElseIsNeverHandedOut(): void
    {
        $oidc = $this->createStub(OidcTokenService::class);
        $oidc->method('getUserFromOidcToken')->willReturn($this->user(99));

        self::assertNull($this->tokens($oidc, ['oidc_access_token' => self::jwt(time() + 300)])->accessTokenFor(self::USER_ID));
    }

    public function testATokenTheInstanceRefusesIsNotHandedOut(): void
    {
        $oidc = $this->createStub(OidcTokenService::class);
        $oidc->method('getUserFromOidcToken')->willThrowException(new OidcAccessDeniedException(OidcAccessDenialReason::cases()[0]));

        self::assertNull($this->tokens($oidc, ['oidc_access_token' => self::jwt(time() + 300)])->accessTokenFor(self::USER_ID));
    }

    public function testAnExpiredTokenIsRenewedWithTheRefreshCookie(): void
    {
        $renewed = self::jwt(time() + 300);
        $oidc = $this->createMock(OidcTokenService::class);
        $oidc->expects(self::once())->method('refreshOidcTokens')->with('refresh-1', 'keycloak')->willReturn([
            'access_token' => $renewed,
            'refresh_token' => 'refresh-2',
            'expires_in' => 300,
            'token_type' => 'Bearer',
            'id_token' => 'id-2',
        ]);
        $oidc->expects(self::once())->method('getUserFromOidcToken')->with($renewed, 'keycloak', true)->willReturn($this->user(self::USER_ID));
        $stack = $this->stack(['oidc_access_token' => self::jwt(time() - 5), 'oidc_refresh_token' => 'refresh-1']);
        $tokens = new OidcRequestToken($stack, $oidc);

        $first = $tokens->accessTokenFor(self::USER_ID);
        $second = $tokens->accessTokenFor(self::USER_ID);

        self::assertSame([$renewed, $renewed], [$first, $second]);
        self::assertSame(
            ['access_token' => $renewed, 'refresh_token' => 'refresh-2', 'expires_in' => 300, 'id_token' => 'id-2', 'provider' => 'keycloak'],
            $stack->getMainRequest()?->attributes->get(OidcRequestToken::RENEWED),
        );
    }

    public function testARefusedTokenIsRenewedOnlyOncePerRequest(): void
    {
        $first = self::jwt(time() + 300, 'a');
        $second = self::jwt(time() + 300, 'b');
        $oidc = $this->createMock(OidcTokenService::class);
        $oidc->method('getUserFromOidcToken')->willReturn($this->user(self::USER_ID));
        $oidc->expects(self::once())->method('refreshOidcTokens')->willReturn(['access_token' => $second, 'refresh_token' => 'refresh-2', 'expires_in' => 300]);
        $tokens = $this->tokens($oidc, ['oidc_access_token' => $first, 'oidc_refresh_token' => 'refresh-1']);

        self::assertSame($first, $tokens->accessTokenFor(self::USER_ID));
        self::assertSame($second, $tokens->accessTokenFor(self::USER_ID, renew: true));
        self::assertNull($tokens->accessTokenFor(self::USER_ID, renew: true));
    }

    public function testAFailedRenewalLeavesNoToken(): void
    {
        $oidc = $this->createStub(OidcTokenService::class);
        $oidc->method('refreshOidcTokens')->willReturn(null);

        self::assertNull($this->tokens($oidc, ['oidc_refresh_token' => 'refresh-1'])->accessTokenFor(self::USER_ID));
    }

    /**
     * @param array<string, string> $cookies
     */
    private function tokens(OidcTokenService $oidc, array $cookies): OidcRequestToken
    {
        return new OidcRequestToken($this->stack($cookies), $oidc);
    }

    /**
     * @param array<string, string> $cookies
     */
    private function stack(array $cookies): RequestStack
    {
        $stack = new RequestStack();
        $stack->push(new Request(cookies: $cookies));

        return $stack;
    }

    private function user(int $id): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    private static function jwt(int $exp, string $jti = 'x'): string
    {
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');

        return $encode(['alg' => 'RS256']).'.'.$encode(['exp' => $exp, 'jti' => $jti]).'.signature';
    }
}
