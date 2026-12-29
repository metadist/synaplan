<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ExternalIdentity;
use App\Entity\User;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Auth\OidcFirstSignInLock;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\ModelConfigService;
use App\Service\OidcUserService;
use App\Tests\Support\FirstSignInLockFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class OidcUserServiceExternalIdentityTest extends TestCase
{
    use \App\Tests\Support\MemoryLevelGrants;
    private UserRepository&MockObject $userRepository;
    private EntityManagerInterface&MockObject $em;
    private ExternalIdentityRepository&MockObject $externalIdentities;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->externalIdentities = $this->createMock(ExternalIdentityRepository::class);

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $query = $this->createMock(Query::class);
        $query->method('getOneOrNullResult')->willReturn(null);
        $qb->method('getQuery')->willReturn($query);
        $this->userRepository->method('createQueryBuilder')->willReturn($qb);
    }

    public function testUpsertsOidcIdentityFromIssuerAndBumpsLastSeen(): void
    {
        $user = $this->keycloakUser(11, 'oidc-ident@synaplan.internal');
        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects(self::once())->method('persist');
        $this->em->expects(self::once())->method('flush');

        $this->externalIdentities->method('findOneByTriple')->willReturn(null);
        $this->externalIdentities->expects(self::once())
            ->method('upsert')
            ->with(11, 'oidc:https://idp.example/realms/synaplan', 'sub-abc')
            ->willReturn($this->createStub(ExternalIdentity::class));

        $this->service()->findOrCreateFromClaims([
            'sub' => 'sub-abc',
            'email' => 'oidc-ident@synaplan.internal',
            'iss' => 'https://idp.example/realms/synaplan',
            'realm_access' => ['roles' => ['default-roles-synaplan']],
        ]);

        self::assertSame('NEW', $user->getUserLevel());
    }

    public function testFindsUserFromIdentityTableBeforeJsonFallback(): void
    {
        $user = $this->keycloakUser(22, 'table-first@synaplan.internal');
        $identity = new ExternalIdentity();
        $identity->setUserId(22);
        $identity->setSource('oidc:https://idp.example');
        $identity->setExternalId('sub-table');

        $this->externalIdentities->expects(self::exactly(2))
            ->method('findOneByTriple')
            ->with('oidc:https://idp.example', '', 'sub-table')
            ->willReturn($identity);
        $this->userRepository->expects(self::once())->method('find')->with(22)->willReturn($user);
        $this->userRepository->expects(self::never())->method('findOneBy');
        $this->em->expects(self::once())->method('persist');
        $this->em->expects(self::once())->method('flush');
        $this->externalIdentities->expects(self::once())
            ->method('upsert')
            ->with(22, 'oidc:https://idp.example', 'sub-table')
            ->willReturn($identity);

        $result = $this->service()->findOrCreateFromClaims([
            'sub' => 'sub-table',
            'email' => 'table-first@synaplan.internal',
            'iss' => 'https://idp.example',
        ]);

        self::assertSame($user, $result);
        self::assertSame('NEW', $result->getUserLevel());
    }

    public function testDoesNotResolveSubBelongingToADifferentIssuer(): void
    {
        // Before the first sign-in waits, again when it is its turn, and for the link.
        $this->externalIdentities->expects(self::exactly(3))
            ->method('findOneByTriple')
            ->with('oidc:https://idp.example', '', 'shared-sub')
            ->willReturn(null);
        $this->userRepository->expects(self::never())->method('find');
        $this->userRepository->method('findOneBy')->willReturn(null);
        $this->em->expects(self::once())
            ->method('persist')
            ->willReturnCallback(static function (User $user): void {
                $ref = new \ReflectionProperty(User::class, 'id');
                $ref->setValue($user, 99);
            });
        $this->em->expects(self::once())->method('flush');
        $this->externalIdentities->expects(self::once())
            ->method('upsert')
            ->with(99, 'oidc:https://idp.example', 'shared-sub')
            ->willReturn($this->createStub(ExternalIdentity::class));

        $result = $this->service()->findOrCreateFromClaims([
            'sub' => 'shared-sub',
            'email' => 'new-issuer@synaplan.internal',
            'iss' => 'https://idp.example',
        ]);

        self::assertSame('new-issuer@synaplan.internal', $result->getMail());
        self::assertSame('keycloak', $result->getProviderId());
    }

    public function testFindExistingBySubjectUsesTheIssuerScopedIdentityBeforeTheLegacyRow(): void
    {
        $user = $this->keycloakUser(6, 'identity-first@synaplan.internal');
        $identity = new ExternalIdentity();
        $identity->setUserId(6);
        $this->externalIdentities->method('findOneByTriple')->willReturn($identity);
        $this->userRepository->expects(self::once())->method('find')->with(6)->willReturn($user);
        $this->userRepository->expects(self::never())->method('findByLegacyOidcSub');

        self::assertSame($user, $this->service()->findExistingBySubject('sub-ada'));
    }

    public function testFindExistingBySubjectRejectsALegacyRowWhoseSubjectDiffers(): void
    {
        $user = $this->keycloakUser(5, 'other@synaplan.internal');
        $user->setUserDetails(['oidc_sub' => 'userA1']);
        $this->externalIdentities->method('findOneByTriple')->willReturn(null);
        $this->userRepository->expects(self::once())->method('findByLegacyOidcSub')->with('user_1')->willReturn($user);

        self::assertNull($this->service()->findExistingBySubject('user_1'));
    }

    public function testFindExistingBySubjectAcceptsTheLegacyRowWhenTheSubjectMatches(): void
    {
        $user = $this->keycloakUser(5, 'ada@synaplan.internal');
        $user->setUserDetails(['oidc_sub' => 'user_1']);
        $this->externalIdentities->method('findOneByTriple')->willReturn(null);
        $this->userRepository->expects(self::once())->method('findByLegacyOidcSub')->with('user_1')->willReturn($user);

        self::assertSame($user, $this->service()->findExistingBySubject('user_1'));
    }

    public function testFallsBackToDiscoveryIssuerWhenIssMissing(): void
    {
        $user = $this->keycloakUser(33, 'no-iss@synaplan.internal');
        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->method('persist');
        $this->em->method('flush');
        $this->externalIdentities->method('findOneByTriple')->willReturn(null);
        $this->externalIdentities->expects(self::once())
            ->method('upsert')
            ->with(33, 'oidc:https://idp.example/realms/synaplan', 'sub-no-iss')
            ->willReturn($this->createStub(ExternalIdentity::class));

        $this->service()->findOrCreateFromClaims([
            'sub' => 'sub-no-iss',
            'email' => 'no-iss@synaplan.internal',
        ]);
    }

    public function testTheSecondOfTwoFirstSignInsJoinsTheAccountTheFirstMade(): void
    {
        $winner = $this->keycloakUser(44, 'twice@synaplan.internal');
        /** @var \ArrayObject<int, User> $stored */
        $stored = new \ArrayObject();
        $this->externalIdentities->method('findOneByTriple')->willReturn(null);
        $this->userRepository->method('findOneBy')->willReturnCallback(static fn (): ?User => $stored[0] ?? null);
        $this->em->expects(self::once())->method('persist')->with($winner);
        // The other sign-in finishes while this one waits for its turn.
        $lock = $this->lockTakenOnce('sub-twice', static fn () => $stored->append($winner));

        self::assertSame($winner, $this->service($lock)->findOrCreateFromClaims($this->firstClaims('twice')));
    }

    public function testAnAccountWhoseLinkIsNotWrittenYetIsWaitedFor(): void
    {
        // The other sign-in stored the account and still writes its roles.
        $user = $this->keycloakUser(45, 'half@synaplan.internal');
        $this->externalIdentities->method('findOneByTriple')->willReturn(null);
        $this->userRepository->method('findOneBy')->willReturn($user);

        self::assertSame($user, $this->service($this->lockTakenOnce('sub-half'))->findOrCreateFromClaims($this->firstClaims('half')));
    }

    public function testALinkedSubjectDoesNotWait(): void
    {
        $user = $this->keycloakUser(46, 'known@synaplan.internal');
        $identity = new ExternalIdentity();
        $identity->setUserId(46);
        $this->externalIdentities->method('findOneByTriple')->willReturn($identity);
        $this->userRepository->method('find')->willReturn($user);
        $lock = $this->createMock(OidcFirstSignInLock::class);
        $lock->expects(self::never())->method('run');

        self::assertSame($user, $this->service($lock)->findOrCreateFromClaims($this->firstClaims('known')));
    }

    /** The lock, had once for this subject after `$meanwhile` happened elsewhere. */
    private function lockTakenOnce(string $sub, ?\Closure $meanwhile = null): OidcFirstSignInLock
    {
        $lock = $this->createMock(OidcFirstSignInLock::class);
        $lock->expects(self::once())
            ->method('run')
            ->with('oidc:https://idp.example', $sub)
            ->willReturnCallback(static function (string $source, string $sub, \Closure $signIn) use ($meanwhile): mixed {
                if (null !== $meanwhile) {
                    $meanwhile();
                }

                return $signIn();
            });

        return $lock;
    }

    /** @return array<string, string> */
    private function firstClaims(string $name): array
    {
        return ['sub' => 'sub-'.$name, 'email' => $name.'@synaplan.internal', 'iss' => 'https://idp.example'];
    }

    private function service(?OidcFirstSignInLock $lock = null): OidcUserService
    {
        $sync = $this->createMock(DirectoryGroupSync::class);
        $sync->method('shouldRun')->willReturn(false);

        $service = new OidcUserService(
            $this->userRepository,
            $this->em,
            $this->createStub(ModelConfigService::class),
            new NullLogger(),
            $this->externalIdentities,
            new OidcClaimResolver(),
            $sync,
            \App\Tests\Support\OidcAccessPolicyFixture::open(),
            'admin',
            'realm_access.roles',
            OidcProvidersFixture::main('https://idp.example/realms/synaplan/.well-known/openid-configuration', 'test-client-id'),
        );
        $service->setLevelGrants($this->levelGrants());
        $service->setFirstSignInLock($lock ?? FirstSignInLockFixture::inMemory());

        return $service;
    }

    private function keycloakUser(int $id, string $email): User
    {
        $user = new User();
        $user->setMail($email);
        $user->setProviderId('keycloak');
        $user->setUserLevel('NEW');
        $user->setUserDetails([]);
        $user->setPaymentDetails([]);
        $ref = new \ReflectionProperty(User::class, 'id');
        $ref->setValue($user, $id);

        return $user;
    }
}
