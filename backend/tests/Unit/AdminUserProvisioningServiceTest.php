<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Exception\ApiKeyPlanRequiredException;
use App\Exception\InvalidApiKeyInputException;
use App\Model\AccountOrigin;
use App\Repository\ApiKeyRepository;
use App\Repository\ExternalIdentityRepository;
use App\Repository\UserRepository;
use App\Service\Admin\AdminUserProvisioningService;
use App\Service\Billing\BillingService;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\UserLifecycleService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AdminUserProvisioningServiceTest extends TestCase
{
    private UserRepository&Stub $userRepository;
    private ApiKeyRepository&MockObject $apiKeyRepository;
    private EntityManagerInterface&Stub $em;
    private UserLifecycleService&Stub $userLifecycle;
    private AdminUserProvisioningService $service;

    protected function setUp(): void
    {
        $this->userRepository = $this->createStub(UserRepository::class);
        $this->apiKeyRepository = $this->createMock(ApiKeyRepository::class);
        $this->em = $this->createStub(EntityManagerInterface::class);
        $this->userLifecycle = $this->createStub(UserLifecycleService::class);

        $qb = $this->createStub(QueryBuilder::class);
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $query = $this->createStub(Query::class);
        $query->method('getOneOrNullResult')->willReturn(null);
        $qb->method('getQuery')->willReturn($query);
        $this->userRepository->method('createQueryBuilder')->willReturn($qb);

        $this->service = new AdminUserProvisioningService(
            $this->userRepository,
            $this->apiKeyRepository,
            $this->em,
            $this->userLifecycle,
            new NullLogger(),
            $this->createStub(ExternalIdentityRepository::class),
            self::openGate(),
        );
    }

    public function testProvisionRejectsEmptySource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->provision('', 'ext-1', 'a@b.test');
    }

    public function testProvisionRejectsInvalidEmail(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->provision('nextcloud', 'ext-1', 'not-an-email');
    }

    public function testProvisionRejectsInvalidLevel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->provision('nextcloud', 'ext-1', 'a@b.test', 'Name', 'ADMIN');
    }

    public function testProvisionRejectsTooShortPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->provision('e2e', 'ext-1', 'a@b.test', null, 'NEW', 'short');
    }

    public function testProvisionPassesPasswordToLifecycleService(): void
    {
        $lifecycle = $this->createMock(UserLifecycleService::class);
        $lifecycle->expects($this->once())
            ->method('createUser')
            ->with(
                'a@b.test',
                'SecurePass123!',
                AdminUserProvisioningService::PROVIDER_ID,
                'WEB',
                'NEW',
                true,
                $this->isArray(),
                AccountOrigin::Provisioned,
                'e2e',
            )
            ->willReturn($this->userWithId(151));

        $service = new AdminUserProvisioningService(
            $this->userRepository,
            $this->apiKeyRepository,
            $this->em,
            $lifecycle,
            new NullLogger(),
            $this->createStub(ExternalIdentityRepository::class),
            self::openGate(),
        );

        $result = $service->provision('e2e', 'ext-1', 'a@b.test', null, 'NEW', 'SecurePass123!');

        $this->assertTrue($result['created']);
        $this->assertSame(151, $result['user']->getId());
    }

    public function testMintApiKeyGeneratesPrefixedKeyWithScopes(): void
    {
        $this->em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn) => $fn());
        $this->apiKeyRepository->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(ApiKey::class), false);

        $user = $this->userWithId(149);
        $result = $this->service->mintApiKeyForUser($user, 'nc-alice', ['chat', 'files']);

        $this->assertStringStartsWith('sk_', $result['plainKey']);
        $this->assertSame(['chat', 'files'], $result['entity']->getScopes());
        $this->assertSame('nc-alice', $result['entity']->getName());
        $this->assertSame('active', $result['entity']->getStatus());
    }

    public function testFindByExternalIdentityStillReadsUserDetails(): void
    {
        $user = $this->userWithId(42);
        $identities = $this->createStub(ExternalIdentityRepository::class);
        $identities->method('findOneByTriple')->willReturn(null);

        $qb = $this->createStub(QueryBuilder::class);
        $qb->method('where')->willReturnSelf();
        $qb->method('andWhere')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('setMaxResults')->willReturnSelf();
        $query = $this->createStub(Query::class);
        $query->method('getOneOrNullResult')->willReturn($user);
        $qb->method('getQuery')->willReturn($query);

        $users = $this->createStub(UserRepository::class);
        $users->method('createQueryBuilder')->willReturn($qb);

        $service = new AdminUserProvisioningService(
            $users,
            $this->apiKeyRepository,
            $this->em,
            $this->userLifecycle,
            new NullLogger(),
            $identities,
            self::openGate(),
        );

        self::assertSame($user, $service->findByExternalIdentity('nextcloud', 'alice'));
    }

    public function testMintApiKeyNamesTheIntegrationWhenNoNameIsSent(): void
    {
        $this->em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn) => $fn());
        $this->apiKeyRepository->method('save');

        $result = $this->service->mintApiKeyForUser($this->userWithId(150), '', [' chat ', 'files', 'chat']);

        $this->assertSame(['chat', 'files'], $result['entity']->getScopes());
        $this->assertSame('external-integration', $result['entity']->getName());
    }

    /**
     * @param array<mixed> $scopes
     */
    #[DataProvider('refusedScopeLists')]
    public function testMintApiKeyHasNoFullAccessDefault(array $scopes): void
    {
        $this->apiKeyRepository->expects($this->never())->method('save');

        $this->expectException(InvalidApiKeyInputException::class);

        $this->service->mintApiKeyForUser($this->userWithId(150), 'nc-alice', $scopes);
    }

    /**
     * @return iterable<string, array{0: array<mixed>}>
     */
    public static function refusedScopeLists(): iterable
    {
        yield 'none' => [[]];
        yield 'unknown' => [['chat', 'admin']];
        yield 'not a string' => [[['chat']]];
        yield 'demo only' => [['freeapi']];
    }

    public function testMintApiKeyRejectsAFreeAccountWhenBillingIsOn(): void
    {
        $service = new AdminUserProvisioningService(
            $this->userRepository,
            $this->apiKeyRepository,
            $this->em,
            $this->userLifecycle,
            new NullLogger(),
            $this->createStub(ExternalIdentityRepository::class),
            new PremiumFeatureGate(new BillingService('sk_test_suite', new StripePriceMap(['PRO' => 'price_1TestSuitePro']))),
        );

        $this->expectException(ApiKeyPlanRequiredException::class);

        $service->mintApiKeyForUser($this->userWithId(150), 'Bot', ['chat']);
    }

    private static function openGate(): PremiumFeatureGate
    {
        return new PremiumFeatureGate(new BillingService('', new StripePriceMap([])));
    }

    private function userWithId(int $id): User
    {
        $user = new User();
        $user->setEmailVerified(true);
        $ref = new \ReflectionProperty(User::class, 'id');
        $ref->setValue($user, $id);

        return $user;
    }
}
