<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Auth;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Auth\OAuthSignupGate;
use App\Service\Auth\RegistrationConfig;
use App\Service\Auth\SignupAdmission;
use App\Service\Auth\SignupBlockedException;
use App\Service\Auth\SignupProtection;
use App\Service\Billing\StripeEntitlement;
use App\Service\Iam\UserLifecycleService;
use App\Service\ModelConfigService;
use App\Service\Referral\DubClient;
use App\Service\Referral\ReferralTracker;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class OAuthSignupGateTest extends TestCase
{
    private SignupProtection&MockObject $protection;
    private UserRepository&MockObject $users;
    private ModelConfigService&MockObject $modelConfig;

    protected function setUp(): void
    {
        $this->protection = $this->createMock(SignupProtection::class);
        $this->users = $this->createMock(UserRepository::class);
        $this->modelConfig = $this->createMock(ModelConfigService::class);
    }

    public function testStateCarriesTheHumanFlagOnlyForAVerifiedToken(): void
    {
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->method('verifyHuman')->willReturnCallback(fn (?string $token): bool => 'tok_ok' === $token);

        $gate = $this->gate();
        $this->assertSame([OAuthSignupGate::STATE_HUMAN => true], $gate->stateExtras(Request::create('/login', 'GET', ['challenge' => 'tok_ok']), 'google'));
        $this->assertSame([], $gate->stateExtras(Request::create('/login', 'GET', ['challenge' => 'tok_bad']), 'google'));
        $this->assertSame([], $gate->stateExtras(Request::create('/login'), 'google'));
    }

    public function testStateStaysPlainWhenNoChallengeProviderIsConfigured(): void
    {
        $this->protection->method('challengeRequired')->willReturn(false);
        $this->protection->expects($this->never())->method('verifyHuman');

        $this->assertSame([], $this->gate()->stateExtras(Request::create('/login', 'GET', ['challenge' => 'anything']), 'github'));
    }

    public function testStateCarriesTheReferralClickIdOfTheStartRequest(): void
    {
        $this->protection->method('challengeRequired')->willReturn(false);

        $gate = $this->gate(referrals: $this->referralTracker('dub_test_not_a_real_key'));
        $fromQuery = Request::create('/login', 'GET', ['referralClickId' => 'Rk4jQnU2tV9xLb1A']);
        $fromCookie = Request::create('/login', 'GET', [], ['dub_id' => 'Cookie12345abc']);

        $this->assertSame([OAuthSignupGate::STATE_REFERRAL => 'Rk4jQnU2tV9xLb1A'], $gate->stateExtras($fromQuery, 'google'));
        $this->assertSame([OAuthSignupGate::STATE_REFERRAL => 'Cookie12345abc'], $gate->stateExtras($fromCookie, 'github'));
        $this->assertSame([], $gate->stateExtras(Request::create('/login', 'GET', ['referralClickId' => '<script>']), 'google'));
    }

    public function testWithoutTheDubKeyTheStateCarriesNoReferral(): void
    {
        $this->protection->method('challengeRequired')->willReturn(false);
        $request = Request::create('/login', 'GET', ['referralClickId' => 'Rk4jQnU2tV9xLb1A'], ['dub_id' => 'Cookie12345abc']);

        $this->assertSame([], $this->gate(referrals: $this->referralTracker(''))->stateExtras($request, 'google'));
    }

    public function testANewAccountReportsTheReferralOfItsStateAndAnExistingOneDoesNot(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn): mixed => $fn());
        $referrals = $this->createMock(ReferralTracker::class);
        $new = new User();
        $referrals->expects($this->once())->method('signedUp')->with($new, 'Rk4jQnU2tV9xLb1A');

        $gate = $this->gate(referrals: $referrals, em: $em);
        $gate->finishSignIn($new, true, [OAuthSignupGate::STATE_REFERRAL => 'Rk4jQnU2tV9xLb1A']);
        $gate->finishSignIn(new User(), false, [OAuthSignupGate::STATE_REFERRAL => 'Rk4jQnU2tV9xLb1A']);
    }

    public function testExistingGoogleAccountSignsInWithoutTheHumanCheck(): void
    {
        $this->users->expects($this->once())->method('findOneBy')->with(['mail' => 'known@example.com'])->willReturn(new User());
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->never())->method('assertEdgeAllowed');
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        $this->gate()->assertGoogleSignup('known@example.com', ['nonce' => 'n1'], '203.0.113.1');
        $this->addToAssertionCount(1);
    }

    public function testNewOAuthAccountIsRefusedByTheEdgeGateBeforeTheHumanCheck(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->once())->method('assertEdgeAllowed')->willThrowException(SignupBlockedException::edgeRequired());
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        try {
            $this->gate()->assertGoogleSignup('new@example.com', ['nonce' => 'keep-me'], '203.0.113.1');
            $this->fail('A new OAuth account that skips the public edge must be refused');
        } catch (SignupBlockedException $e) {
            $this->assertSame(SignupBlockedException::CODE_EDGE_REQUIRED, $e->getReasonCode());
            $this->assertSame('signup_edge_required', $e->getErrorCodeParam());
        }
    }

    public function testReturningAppleUserIsFoundBySubjectWhenTheEmailIsMissing(): void
    {
        $this->users->expects($this->once())->method('findByAppleSub')->with('apple-sub-1')->willReturn(new User());
        $this->users->expects($this->never())->method('findOneBy');
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        $this->gate()->assertAppleSignup('apple-sub-1', null, ['nonce' => 'n-apple'], '203.0.113.1');
        $this->addToAssertionCount(1);
    }

    public function testReturningGitHubUserIsFoundByIdWhenTheEmailIsHidden(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->users->expects($this->once())->method('findByGithubId')->with(99)->willReturn(new User());
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        $this->gate()->assertGithubSignup(null, 99, ['nonce' => 'n-gh'], '203.0.113.1');
        $this->addToAssertionCount(1);
    }

    public function testNewAccountNeedsTheHumanFlagFromTheStateWhenAProviderIsConfigured(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        try {
            $this->gate()->assertGoogleSignup('new@example.com', ['nonce' => 'x'], '203.0.113.1');
            $this->fail('A new OAuth account without the human flag must be refused');
        } catch (SignupBlockedException $e) {
            $this->assertSame(SignupBlockedException::CODE_CHALLENGE_REQUIRED, $e->getReasonCode());
            $this->assertSame('signup_challenge_required', $e->getErrorCodeParam());
        }
    }

    public function testNewAccountWithTheHumanFlagStillGoesThroughTheLimits(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->once())->method('assertSignupAllowed')->with('203.0.113.1');

        $this->gate()->assertGoogleSignup('new@example.com', ['nonce' => 'n2', OAuthSignupGate::STATE_HUMAN => true], '203.0.113.1');
    }

    public function testTheInvitationCodeInTheSignedStateReachesTheLimitsCheck(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->method('challengeRequired')->willReturn(false);
        $this->protection->expects($this->once())->method('assertSignupAllowed')->with('203.0.113.1', 'BHTB2345CQA7');

        $this->gate()->assertGoogleSignup('invited@example.com', ['nonce' => 'n9', 'code' => 'BHTB2345CQA7'], '203.0.113.1');
    }

    public function testTheSameNonceCannotCreateASecondAccount(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->once())->method('assertSignupAllowed');
        $gate = $this->gate();
        $state = ['nonce' => 'once', OAuthSignupGate::STATE_HUMAN => true];

        $gate->assertGoogleSignup('first@example.com', $state, '203.0.113.1');

        $this->expectException(SignupBlockedException::class);
        $gate->assertGoogleSignup('second@example.com', $state, '203.0.113.2');
    }

    public function testABrowserNativeFlagDoesNotSkipTheHumanCheck(): void
    {
        $this->users->method('findByAppleSub')->willReturn(null);
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        $this->expectException(SignupBlockedException::class);
        $this->gate()->assertAppleSignup('new-sub', 'new@example.com', ['nonce' => 'n3', 'native' => true], '203.0.113.1');
    }

    public function testVerifiedAppleNativeSheetSkipsTheHumanCheckButKeepsTheLimits(): void
    {
        $this->users->method('findByAppleSub')->willReturn(null);
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->method('challengeRequired')->willReturn(true);
        $this->protection->expects($this->once())->method('assertSignupAllowed')->with('203.0.113.1');

        $this->gate()->assertAppleSignup('new-sub', 'new@example.com', [], '203.0.113.1', true);
    }

    public function testANewAddressIsClosedWhenSelfSignUpIsOff(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->protection->expects($this->never())->method('assertSignupAllowed');
        $this->protection->expects($this->never())->method('challengeRequired');

        try {
            $this->gate(false)->assertGoogleSignup('new@example.com', [], '203.0.113.1');
            $this->fail('A new account must be refused when self-sign-up is off');
        } catch (SignupBlockedException $e) {
            $this->assertSame(SignupBlockedException::CODE_CLOSED, $e->getReasonCode());
            $this->assertSame(403, $e->getHttpStatus());
            $this->assertSame('signup_closed', $e->getErrorCodeParam());
        }
    }

    public function testAnExistingAddressStillSignsInWhenSelfSignUpIsOff(): void
    {
        $this->users->method('findOneBy')->willReturn(new User());
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        $this->gate(false)->assertGoogleSignup('known@example.com', ['nonce' => 'n1'], '203.0.113.1');
        $this->addToAssertionCount(1);
    }

    public function testClosedSwitchRefusesNewAccountsAtEveryOAuthDoorIncludingInvitationCodes(): void
    {
        $this->users->method('findOneBy')->willReturn(null);
        $this->users->method('findByGithubId')->willReturn(null);
        $this->users->method('findByAppleSub')->willReturn(null);
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        $gate = $this->gate(false);
        $stateWithCode = ['nonce' => 'n-code', 'code' => 'BHTB2345CQA7', OAuthSignupGate::STATE_HUMAN => true];

        foreach ([
            fn () => $gate->assertGoogleSignup('new@example.com', $stateWithCode, '203.0.113.1'),
            fn () => $gate->assertGithubSignup('new@example.com', 12345, $stateWithCode, '203.0.113.1'),
            fn () => $gate->assertAppleSignup('apple-sub-new', 'new@example.com', $stateWithCode, '203.0.113.1', false),
            fn () => $gate->assertAppleSignup('apple-sub-native', 'new@example.com', ['code' => 'BHTB2345CQA7'], '203.0.113.1', true),
        ] as $call) {
            try {
                $call();
                $this->fail('Closed switch must refuse every OAuth self-sign-up door even with an invitation code');
            } catch (SignupBlockedException $e) {
                $this->assertSame(SignupBlockedException::CODE_CLOSED, $e->getReasonCode());
                $this->assertSame(403, $e->getHttpStatus());
            }
        }
    }

    public function testExistingAccountsStillSignInAtEveryOAuthDoorWhenSelfSignUpIsOff(): void
    {
        $existing = new User();
        $this->users->method('findOneBy')->willReturn($existing);
        $this->users->method('findByGithubId')->willReturn($existing);
        $this->users->method('findByAppleSub')->willReturn($existing);
        $this->protection->expects($this->never())->method('assertSignupAllowed');

        $gate = $this->gate(false);
        $gate->assertGoogleSignup('known@example.com', ['nonce' => 'n1'], '203.0.113.1');
        $gate->assertGithubSignup(null, 99, ['nonce' => 'n2'], '203.0.113.1');
        $gate->assertAppleSignup('apple-sub-1', null, ['nonce' => 'n3'], '203.0.113.1', false);
        $gate->assertAppleSignup('apple-sub-1', null, [], '203.0.113.1', true);
        $this->addToAssertionCount(4);
    }

    public function testCompleteNewUserInitialisesTheModelDefaults(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(42);
        $this->modelConfig->expects($this->once())->method('initializeNewUserDefaults')->with(42);

        $this->gate()->completeNewUser($user);
    }

    public function testANewOAuthAccountIsAdmittedInsideOneTransaction(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $phase = 'before';
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('persist')->with($user);
        $em->expects($this->once())->method('flush')->willReturnCallback(function () use (&$phase): void {
            self::assertSame('inside', $phase);
        });
        $em->expects($this->once())->method('wrapInTransaction')->willReturnCallback(function (callable $fn) use (&$phase): void {
            $phase = 'inside';
            $fn();
        });
        $admission = $this->createMock(SignupAdmission::class);
        $admission->method('resolve')->willThrowException(SignupBlockedException::codeInvalid());

        $gate = new OAuthSignupGate(
            $this->protection,
            $this->users,
            $this->modelConfig,
            new RateLimiterFactory([
                'id' => 'oauth_signup_nonce',
                'policy' => 'sliding_window',
                'limit' => 1,
                'interval' => '10 minutes',
            ], new InMemoryStorage()),
            new NullLogger(),
            $admission,
            $em,
            $this->registration(),
            $this->createMock(UserLifecycleService::class),
            $this->createMock(ReferralTracker::class),
        );

        $this->expectException(SignupBlockedException::class);
        $gate->finishSignIn($user, true, ['code' => 'ABCD2345']);
    }

    private function referralTracker(string $dubKey): ReferralTracker
    {
        return new ReferralTracker(
            new DubClient(new MockHttpClient(), $dubKey),
            $this->createStub(UserRepository::class),
            $this->createStub(StripeEntitlement::class),
            $this->createStub(MessageBusInterface::class),
            new RequestStack(),
            new NullLogger(),
        );
    }

    private function gate(bool $registrationEnabled = true, ?ReferralTracker $referrals = null, ?EntityManagerInterface $em = null): OAuthSignupGate
    {
        $nonces = new RateLimiterFactory([
            'id' => 'oauth_signup_nonce',
            'policy' => 'sliding_window',
            'limit' => 1,
            'interval' => '10 minutes',
        ], new InMemoryStorage());

        $admission = $this->createMock(SignupAdmission::class);
        $admission->method('resolve')->willReturn(null);

        return new OAuthSignupGate($this->protection, $this->users, $this->modelConfig, $nonces, new NullLogger(), $admission, $em ?? $this->createMock(EntityManagerInterface::class), $this->registration($registrationEnabled), $this->createMock(UserLifecycleService::class), $referrals ?? $this->createMock(ReferralTracker::class));
    }

    private function registration(bool $enabled = true): RegistrationConfig
    {
        $registration = $this->createMock(RegistrationConfig::class);
        $registration->method('isEnabled')->willReturn($enabled);

        return $registration;
    }
}
