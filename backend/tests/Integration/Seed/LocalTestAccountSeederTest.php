<?php

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use App\Entity\User;
use App\Model\AccountLevel;
use App\Model\AccountOrigin;
use App\Repository\UserLevelGrantRepository;
use App\Repository\UserRepository;
use App\Security\LocalTestAccountGate;
use App\Seed\LocalTestAccountSeeder;
use App\Service\Billing\BillingService;
use App\Service\Billing\StripePriceMap;
use App\Service\Iam\LevelGrantSource;
use App\Service\Iam\UserDeletionService;
use App\Service\Iam\UserLifecycleService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The seat test accounts exist on a development install with billing on,
 * and nowhere else. The seeder is built by hand here: the kernel of this
 * suite runs in `test`, where it adds nothing.
 */
final class LocalTestAccountSeederTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->removeSeatAccounts();
        // The seeder leaves an install without accounts alone, so there is one.
        self::getContainer()->get(UserLifecycleService::class)
            ->createUser('anchor-'.bin2hex(random_bytes(6)).'@seat-accounts.example.test');
    }

    protected function tearDown(): void
    {
        $this->removeSeatAccounts();
        parent::tearDown();
    }

    public function testADevelopmentInstallWithBillingGetsOneAccountPerSeat(): void
    {
        $result = $this->seeder()->seed();

        self::assertSame(count(AccountLevel::SEATS), $result->inserted);
        self::assertSame(0, $result->skipped);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $grants = self::getContainer()->get(UserLevelGrantRepository::class);
        $this->em->clear();
        foreach (AccountLevel::SEATS as $level) {
            $account = $this->account($level);
            self::assertInstanceOf(User::class, $account, $level);
            self::assertSame($level, $account->getUserLevel());
            self::assertSame($level, $account->getRateLimitLevel());
            self::assertTrue($account->isEmailVerified());
            self::assertTrue($account->isActive());
            self::assertSame(AccountOrigin::System, $account->getOrigin());
            self::assertSame(AccountOrigin::REF_LOCAL_TEST, $account->getOriginRef());
            self::assertTrue(LocalTestAccountGate::covers($account));
            self::assertTrue($hasher->isPasswordValid($account, LocalTestAccountSeeder::passwordOf($level)));
            // The level is a grant like the one People → Users writes, so the account keeps it.
            self::assertSame($level, $grants->findOne((int) $account->getId(), LevelGrantSource::ADMIN)?->getLevel());
        }
    }

    public function testASecondRunAddsNothing(): void
    {
        $this->seeder()->seed();

        $again = $this->seeder()->seed();

        self::assertSame(0, $again->inserted);
        self::assertSame(count(AccountLevel::SEATS), $again->skipped);
    }

    public function testAnAddressThatExistsIsLeftAsItIs(): void
    {
        $taken = AccountLevel::SEATS[0];
        $mine = self::getContainer()->get(UserLifecycleService::class)->createUser(
            LocalTestAccountSeeder::mailOf($taken),
            origin: AccountOrigin::Signup,
            originRef: 'email',
        );

        $result = $this->seeder()->seed();

        self::assertSame(count(AccountLevel::SEATS) - 1, $result->inserted);
        self::assertSame(1, $result->skipped);
        $this->em->clear();
        $kept = $this->account($taken);
        self::assertInstanceOf(User::class, $kept);
        self::assertSame($mine->getId(), $kept->getId());
        self::assertSame(AccountLevel::FREE, $kept->getUserLevel());
        self::assertSame(AccountOrigin::Signup, $kept->getOrigin());
        self::assertFalse(LocalTestAccountGate::covers($kept));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function installsThatGetNothing(): iterable
    {
        yield 'production, billing on' => ['prod', true];
        yield 'the test stack, billing on' => ['test', true];
        yield 'development without billing' => ['dev', false];
    }

    #[DataProvider('installsThatGetNothing')]
    public function testEveryOtherInstallGetsNothing(string $environment, bool $billing): void
    {
        $result = $this->seeder($environment, $billing)->seed();

        self::assertSame(0, $result->inserted);
        self::assertSame(0, $result->skipped);
        foreach (AccountLevel::SEATS as $level) {
            self::assertNull($this->account($level), $level);
        }
    }

    public function testADatabaseWithoutAccountsStaysEmptyForTheFirstRunSetup(): void
    {
        $empty = $this->createStub(UserRepository::class);
        $empty->method('countAll')->willReturn(0);

        $result = $this->seeder(users: $empty)->seed();

        self::assertSame(0, $result->inserted);
        foreach (AccountLevel::SEATS as $level) {
            self::assertNull($this->account($level), $level);
        }
    }

    private function seeder(string $environment = LocalTestAccountGate::ENVIRONMENT, bool $billing = true, ?UserRepository $users = null): LocalTestAccountSeeder
    {
        return new LocalTestAccountSeeder(
            $users ?? self::getContainer()->get(UserRepository::class),
            self::getContainer()->get(UserLifecycleService::class),
            // The key and the price id are made up; a real one never reaches a test.
            $billing ? new BillingService('sk_test_suite', new StripePriceMap(['PRO' => 'price_1TestSuitePro'])) : new BillingService('', new StripePriceMap([])),
            new LocalTestAccountGate($environment),
        );
    }

    private function account(string $level): ?User
    {
        return $this->em->getRepository(User::class)->findOneBy(['mail' => LocalTestAccountSeeder::mailOf($level)]);
    }

    private function removeSeatAccounts(): void
    {
        $this->em->clear();
        $users = $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.mail IN (:mails) OR u.mail LIKE :anchor')
            ->setParameter('mails', array_map(LocalTestAccountSeeder::mailOf(...), AccountLevel::SEATS))
            ->setParameter('anchor', 'anchor-%@seat-accounts.example.test')
            ->getQuery()->getResult();
        foreach ($users as $user) {
            self::getContainer()->get(UserDeletionService::class)->deleteUser($user);
        }
    }
}
