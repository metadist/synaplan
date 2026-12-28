<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\User;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Auth\OidcAccessDenialReason;
use App\Service\Auth\OidcAccessDeniedException;
use App\Service\Auth\OidcClaimResolver;
use App\Service\Iam\DirectoryGroupSync;
use App\Service\ModelConfigService;
use App\Service\OidcUserService;
use App\Tests\Support\FirstSignInLockFixture;
use App\Tests\Support\OidcAccessPolicyFixture;
use App\Tests\Support\OidcProvidersFixture;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

class OidcUserServiceTest extends TestCase
{
    use \App\Tests\Support\MemoryLevelGrants;
    private UserRepository&MockObject $userRepository;
    private EntityManagerInterface&MockObject $em;
    private ModelConfigService&MockObject $modelConfigService;
    private ExternalIdentityRepository&MockObject $externalIdentities;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->modelConfigService = $this->createMock(ModelConfigService::class);
        $this->externalIdentities = $this->createMock(ExternalIdentityRepository::class);
        $this->externalIdentities->method('findOneByTriple')->willReturn(null);
        $this->externalIdentities->method('upsert')->willReturn(
            $this->createStub(\App\Entity\ExternalIdentity::class),
        );

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $query = $this->createMock(Query::class);
        $query->method('getOneOrNullResult')->willReturn(null);
        $qb->method('getQuery')->willReturn($query);
        $this->userRepository->method('createQueryBuilder')->willReturn($qb);
    }

    private function createService(
        string $oidcAdminRoles = 'admin,realm-admin,synaplan-admin,administrator',
        string $oidcRoleClaims = 'realm_access.roles,resource_access.{client_id}.roles,groups',
        string $oidcClientId = 'test-client-id',
        bool $allowUserProvisioning = true,
    ): OidcUserService {
        $sync = $this->createMock(DirectoryGroupSync::class);
        $sync->method('shouldRun')->willReturn(false);

        $service = new OidcUserService(
            $this->userRepository,
            $this->em,
            $this->modelConfigService,
            new NullLogger(),
            $this->externalIdentities,
            new OidcClaimResolver(),
            $sync,
            OidcAccessPolicyFixture::with(allowUserProvisioning: $allowUserProvisioning),
            $oidcAdminRoles,
            $oidcRoleClaims,
            OidcProvidersFixture::main('https://idp.example/realms/synaplan/.well-known/openid-configuration', $oidcClientId),
        );
        $service->setLevelGrants($this->levelGrants($oidcAdminRoles));
        $service->setFirstSignInLock(FirstSignInLockFixture::inMemory());

        return $service;
    }

    private function getPrivateProperty(object $object, string $property): mixed
    {
        $ref = new \ReflectionProperty($object, $property);

        return $ref->getValue($object);
    }

    private function makeKeycloakUser(string $email, string $userLevel): User
    {
        $user = new User();
        $user->setMail($email);
        $user->setProviderId('keycloak');
        $user->setUserLevel($userLevel);
        $user->setUserDetails([]);
        $user->setPaymentDetails([]);

        return $user;
    }

    private function makeGoogleUser(string $email): User
    {
        $user = new User();
        $user->setMail($email);
        $user->setProviderId('google');
        $user->setUserLevel('NEW');
        $user->setUserDetails([]);
        $user->setPaymentDetails([]);

        return $user;
    }

    // ========== Constructor: OIDC_ADMIN_ROLES parsing ==========

    public function testConstructorParsesCommaSeparatedAdminRoles(): void
    {
        $service = $this->createService('admin,realm-admin,superuser');
        $roles = $this->getPrivateProperty($service, 'adminRoleNames');

        $this->assertSame(['admin', 'realm-admin', 'superuser'], $roles);
    }

    public function testConstructorLowercasesAdminRoles(): void
    {
        $service = $this->createService('Admin,REALM-ADMIN,SuperUser');
        $roles = $this->getPrivateProperty($service, 'adminRoleNames');

        $this->assertSame(['admin', 'realm-admin', 'superuser'], $roles);
    }

    public function testConstructorTrimsWhitespaceFromAdminRoles(): void
    {
        $service = $this->createService(' admin , realm-admin , superuser ');
        $roles = $this->getPrivateProperty($service, 'adminRoleNames');

        $this->assertSame(['admin', 'realm-admin', 'superuser'], $roles);
    }

    public function testConstructorHandlesEmptyAdminRoles(): void
    {
        $service = $this->createService('');
        $roles = $this->getPrivateProperty($service, 'adminRoleNames');

        $this->assertSame([''], $roles);
    }

    public function testConstructorHandlesSingleAdminRole(): void
    {
        $service = $this->createService('administrator');
        $roles = $this->getPrivateProperty($service, 'adminRoleNames');

        $this->assertSame(['administrator'], $roles);
    }

    // ========== Constructor: OIDC_ROLE_CLAIMS parsing ==========

    public function testConstructorParsesDefaultClaimPaths(): void
    {
        $service = $this->createService();
        $paths = $this->getPrivateProperty($service, 'roleClaimPaths');

        $this->assertCount(3, $paths);
        $this->assertSame(['realm_access', 'roles'], $paths[0]);
        $this->assertSame(['resource_access', 'test-client-id', 'roles'], $paths[1]);
        $this->assertSame(['groups'], $paths[2]);
    }

    public function testConstructorParsesCustomClaimPaths(): void
    {
        $service = $this->createService(oidcRoleClaims: 'roles,custom.nested.path');
        $paths = $this->getPrivateProperty($service, 'roleClaimPaths');

        $this->assertCount(2, $paths);
        $this->assertSame(['roles'], $paths[0]);
        $this->assertSame(['custom', 'nested', 'path'], $paths[1]);
    }

    public function testConstructorReplacesClientIdPlaceholder(): void
    {
        $service = $this->createService(oidcRoleClaims: 'resource_access.{client_id}.roles');
        $paths = $this->getPrivateProperty($service, 'roleClaimPaths');

        $this->assertCount(1, $paths);
        $this->assertSame(['resource_access', 'test-client-id', 'roles'], $paths[0]);
    }

    public function testConstructorTrimsWhitespaceInClaimPaths(): void
    {
        $service = $this->createService(oidcRoleClaims: ' roles , groups ');
        $paths = $this->getPrivateProperty($service, 'roleClaimPaths');

        $this->assertCount(2, $paths);
        $this->assertSame(['roles'], $paths[0]);
        $this->assertSame(['groups'], $paths[1]);
    }

    public function testConstructorSkipsEmptyClaimPathSegments(): void
    {
        $service = $this->createService(oidcRoleClaims: 'roles,,groups,');
        $paths = $this->getPrivateProperty($service, 'roleClaimPaths');

        $this->assertCount(2, $paths);
        $this->assertSame(['roles'], $paths[0]);
        $this->assertSame(['groups'], $paths[1]);
    }

    public function testConstructorHandlesEscapedDotsInClaimPaths(): void
    {
        $service = $this->createService(oidcRoleClaims: 'https://myapp\.com/roles');
        $paths = $this->getPrivateProperty($service, 'roleClaimPaths');

        $this->assertCount(1, $paths);
        $this->assertSame(['https://myapp.com/roles'], $paths[0]);
    }

    // ========== findOrCreateFromClaims: admin promotion/demotion ==========

    public function testPromotesToAdminWhenOidcRoleMatches(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('test@example.com', 'FREE');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'realm_access' => ['roles' => ['administrator', 'default-roles-synaplan']],
        ]);

        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    public function testDemotesAdminWhenOidcRoleRemoved(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('test@example.com', 'ADMIN');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'realm_access' => ['roles' => ['default-roles-synaplan']],
        ]);

        // A local administrator has no directory grant. Losing a role that
        // was never what made them an administrator leaves them one.
        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    public function testADirectoryAdminDropsWhenTheRoleLeaves(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('directory-admin@example.com', 'NEW');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->exactly(4))->method('persist');
        $this->em->expects($this->exactly(4))->method('flush');

        $service->findOrCreateFromClaims([
            'sub' => 'sub-dir',
            'email' => 'directory-admin@example.com',
            'realm_access' => ['roles' => ['administrator']],
        ]);
        $this->assertSame('ADMIN', $user->getUserLevel());

        $service->findOrCreateFromClaims([
            'sub' => 'sub-dir',
            'email' => 'directory-admin@example.com',
            'realm_access' => ['roles' => ['member']],
        ]);

        $this->assertSame('NEW', $user->getUserLevel());

        $service->findOrCreateFromClaims([
            'sub' => 'sub-dir',
            'email' => 'directory-admin@example.com',
            'realm_access' => ['roles' => ['administrator']],
        ]);
        $this->assertSame('ADMIN', $user->getUserLevel());

        $service->findOrCreateFromClaims([
            'sub' => 'sub-dir',
            'email' => 'directory-admin@example.com',
        ]);

        $this->assertSame('NEW', $user->getUserLevel());
    }

    public function testALegacyUnmigratedDirectoryAdminDropsWhenTheRoleLeaves(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('legacy-dir-admin@example.com', 'ADMIN');
        $user->setUserDetails(['oidc_roles' => ['administrator']]);

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-legacy-dir',
            'email' => 'legacy-dir-admin@example.com',
            'realm_access' => ['roles' => ['member']],
        ]);

        $this->assertSame('NEW', $result->getUserLevel());
        $this->assertNotContains('ROLE_ADMIN', $result->getRoles());
        $this->assertSame(['member'], $result->getUserDetails()['oidc_roles']);
    }

    public function testKeepsAdminWhenOidcRoleStillPresent(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('test@example.com', 'ADMIN');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'realm_access' => ['roles' => ['administrator']],
        ]);

        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    public function testDoesNotPromoteWhenNoMatchingRole(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('test@example.com', 'NEW');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'realm_access' => ['roles' => ['viewer', 'editor']],
        ]);

        $this->assertSame('NEW', $result->getUserLevel());
    }

    public function testAdminMatchIsCaseInsensitive(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('test@example.com', 'FREE');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'realm_access' => ['roles' => ['Administrator']],
        ]);

        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    public function testChecksResourceAccessRoles(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('test@example.com', 'FREE');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'resource_access' => [
                'test-client-id' => ['roles' => ['administrator']],
            ],
        ]);

        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    public function testChecksGroupsClaim(): void
    {
        $service = $this->createService('administrator');
        $user = $this->makeKeycloakUser('test@example.com', 'FREE');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'groups' => ['administrator', '/users'],
        ]);

        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    // ========== findOrCreateFromClaims: custom claim paths ==========

    public function testExtractsFlatRolesClaim(): void
    {
        $service = $this->createService(
            oidcAdminRoles: 'administrator',
            oidcRoleClaims: 'roles',
        );
        $user = $this->makeKeycloakUser('test@example.com', 'NEW');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'roles' => ['administrator', 'viewer'],
        ]);

        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    public function testExtractsEscapedDotClaim(): void
    {
        $service = $this->createService(
            oidcAdminRoles: 'admin',
            oidcRoleClaims: 'https://myapp\.com/roles',
        );
        $user = $this->makeKeycloakUser('test@example.com', 'NEW');

        $this->userRepository->method('findOneBy')->willReturn($user);
        $this->em->expects($this->once())->method('persist');
        $this->em->expects($this->once())->method('flush');

        $result = $service->findOrCreateFromClaims([
            'sub' => 'sub-123',
            'email' => 'test@example.com',
            'https://myapp.com/roles' => ['admin', 'user'],
        ]);

        $this->assertSame('ADMIN', $result->getUserLevel());
    }

    public function testFindOrCreateFromClaimsThrowsGenericMessageWhenEmailBoundToNonKeycloakProvider(): void
    {
        $service = $this->createService();
        $googleUser = $this->makeGoogleUser('overlap@example.com');

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $query = $this->createMock(Query::class);
        $query->method('getOneOrNullResult')->willReturn(null);
        $qb->method('getQuery')->willReturn($query);
        $this->userRepository->method('createQueryBuilder')->willReturn($qb);
        $this->userRepository->expects(self::any())->method('findOneBy')->with(['mail' => 'overlap@example.com'])->willReturn($googleUser);

        $this->em->expects($this->never())->method('persist');

        $this->expectException(CustomUserMessageAuthenticationException::class);
        $this->expectExceptionMessage('Authentication failed.');

        $service->findOrCreateFromClaims([
            'sub' => 'oidc-sub-xyz',
            'email' => 'overlap@example.com',
        ]);
    }

    // ========== findOrCreateFromClaims: mail address fallback ==========

    public function testAnUnverifiedMailAddressDoesNotSignInToAnExistingAccount(): void
    {
        $service = $this->createService();
        $this->userRepository->method('findOneBy')->willReturn($this->makeKeycloakUser('victim@example.com', 'NEW'));
        $this->em->expects($this->never())->method('persist');

        foreach ([false, 'false'] as $verified) {
            try {
                $service->findOrCreateFromClaims([
                    'sub' => 'someone-else',
                    'email' => 'victim@example.com',
                    'email_verified' => $verified,
                ]);
                self::fail('An unverified address must not sign in to the account that owns it.');
            } catch (OidcAccessDeniedException $e) {
                self::assertSame(OidcAccessDenialReason::EmailNotVerified, $e->reason);
            }
        }
    }

    public function testAVerifiedOrUnstatedMailAddressStillFindsTheAccount(): void
    {
        $service = $this->createService();
        $user = $this->makeKeycloakUser('ada@example.com', 'NEW');
        $this->userRepository->method('findOneBy')->willReturn($user);

        self::assertSame($user, $service->findOrCreateFromClaims([
            'sub' => 'recreated-sub',
            'email' => 'ada@example.com',
            'email_verified' => true,
        ]));
        self::assertSame($user, $service->findOrCreateFromClaims([
            'sub' => 'recreated-sub',
            'email' => 'ada@example.com',
        ]), 'a provider that sends no email_verified is trusted as before');
    }

    // ========== findOrCreateFromClaims: provisioning switch ==========

    public function testNoAccountIsCreatedWhenProvisioningIsOff(): void
    {
        $service = $this->createService(allowUserProvisioning: false);
        $this->userRepository->method('findOneBy')->willReturn(null);

        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('flush');
        $this->modelConfigService->expects($this->never())->method('initializeNewUserDefaults');

        try {
            $service->findOrCreateFromClaims(['sub' => 'new-sub', 'email' => 'new@example.com']);
            self::fail('A new identity must not be provisioned when provisioning is off');
        } catch (OidcAccessDeniedException $e) {
            self::assertSame(OidcAccessDenialReason::ProvisioningDisabled, $e->reason);
        }
    }

    public function testExistingAccountStillSignsInWhenProvisioningIsOff(): void
    {
        $service = $this->createService(allowUserProvisioning: false);
        $user = $this->makeKeycloakUser('known@example.com', 'NEW');
        $this->userRepository->method('findOneBy')->willReturn($user);

        $result = $service->findOrCreateFromClaims(['sub' => 'known-sub', 'email' => 'known@example.com']);

        self::assertSame($user, $result);
    }

    public function testKindeRoleObjectsArePickedUpForAdminPromotion(): void
    {
        $service = $this->createService('admin', 'roles');
        $user = $this->makeKeycloakUser('ada@example.com', 'NEW');
        $this->userRepository->method('findOneBy')->willReturn($user);

        $result = $service->findOrCreateFromClaims([
            'sub' => 'kinde-sub',
            'email' => 'ada@example.com',
            'roles' => [['id' => 'r1', 'key' => 'admin', 'name' => 'Admin']],
        ]);

        self::assertSame('ADMIN', $result->getUserLevel());
        self::assertSame(['admin'], $result->getUserDetails()['oidc_roles']);
    }
}
