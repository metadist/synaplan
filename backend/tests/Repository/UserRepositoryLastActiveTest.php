<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Model\AdminUserSort;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * BUSER.BLASTACTIVE: at most one write per account and minute, by a
 * statement of its own and never by the unit of work, and the orders of
 * Admin → People → Users that read it.
 */
final class UserRepositoryLastActiveTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private UserRepository $users;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine')->getManager();
        $this->users = self::getContainer()->get(UserRepository::class);
    }

    public function testANewAccountWasNeverActive(): void
    {
        $id = (int) $this->persistUser('last-active-new-'.bin2hex(random_bytes(3)))->getId();
        $this->em->clear();

        $fresh = $this->users->find($id);
        self::assertInstanceOf(User::class, $fresh);
        self::assertNull($fresh->getLastActiveAt());
        self::assertNull($fresh->getLastActiveVia());
        self::assertSame([0, ''], $this->stored($id));
    }

    public function testOnlyTheFirstActivityOfAMinuteIsStored(): void
    {
        $user = $this->persistUser('last-active-minute-'.bin2hex(random_bytes(3)));
        $now = time();

        $this->users->touchLastActive($user, AccountActivityChannel::Web, $now);
        $this->users->touchLastActive($user, AccountActivityChannel::Api, $now + 59);

        self::assertSame([$now, 'web'], $this->stored((int) $user->getId()));
        self::assertSame($now, $user->getLastActiveAt());
        self::assertSame(AccountActivityChannel::Web, $user->getLastActiveVia());
    }

    public function testARequestThatLoadedTheAccountEarlierDoesNotWriteTheSameMinuteAgain(): void
    {
        $id = (int) $this->persistUser('last-active-race-'.bin2hex(random_bytes(3)))->getId();
        $this->em->clear();
        $first = $this->users->find($id);
        $this->em->clear();
        $second = $this->users->find($id);
        self::assertInstanceOf(User::class, $first);
        self::assertInstanceOf(User::class, $second);
        $now = time();

        $this->users->touchLastActive($first, AccountActivityChannel::Web, $now);
        $this->users->touchLastActive($second, AccountActivityChannel::Api, $now + 30);
        self::assertSame([$now, 'web'], $this->stored($id));
        self::assertSame($now, $second->getLastActiveAt());
        self::assertSame(AccountActivityChannel::Web, $second->getLastActiveVia());

        $this->users->touchLastActive($second, AccountActivityChannel::Api, $now + 60);
        self::assertSame([$now + 60, 'api'], $this->stored($id));
        self::assertSame($now + 60, $second->getLastActiveAt());
    }

    public function testTheUnitOfWorkNeverWritesTheActivityColumns(): void
    {
        $id = (int) $this->persistUser('last-active-flush-'.bin2hex(random_bytes(3)))->getId();
        $this->em->clear();
        $loaded = $this->users->find($id);
        self::assertInstanceOf(User::class, $loaded);
        $this->em->getConnection()->executeStatement(
            "UPDATE BUSER SET BLASTACTIVE = 1797260000, BLASTACTIVEVIA = 'api' WHERE BID = :id",
            ['id' => $id],
        );

        $loaded->noteLastActive(1700000000, AccountActivityChannel::Web);
        $loaded->setUserDetails(['display_name' => 'Ada']);
        $this->em->flush();

        self::assertSame([1797260000, 'api'], $this->stored($id));
    }

    public function testTheAdminOrdersPutNeverActiveAccountsLastOrFirst(): void
    {
        $tag = 'last-active-order-'.bin2hex(random_bytes(3));
        $never = $this->persistUser($tag.'-never');
        $recent = $this->persistUser($tag.'-recent');
        $old = $this->persistUser($tag.'-old');
        $now = time();
        $this->users->touchLastActive($old, AccountActivityChannel::Web, $now - 7200);
        $this->users->touchLastActive($recent, AccountActivityChannel::Api, $now);
        $this->em->clear();

        self::assertSame([$old->getId(), $recent->getId(), $never->getId()], $this->ids($tag, AdminUserSort::Newest));
        self::assertSame([$recent->getId(), $old->getId(), $never->getId()], $this->ids($tag, AdminUserSort::LastActive));
        self::assertSame([$never->getId(), $old->getId(), $recent->getId()], $this->ids($tag, AdminUserSort::Inactive));
    }

    public function testTheAdminSearchTakesUnderscoreAndPercentLiterally(): void
    {
        $tag = 'last_active_like_'.bin2hex(random_bytes(3));
        $match = $this->persistUser($tag);
        $this->persistUser(str_replace('_', 'x', $tag));

        $page = $this->users->findAdminPage($tag, AdminUserSort::Newest, 0, 50);

        self::assertSame(1, $page['total']);
        self::assertSame([$match->getId()], array_map(static fn (User $user): ?int => $user->getId(), $page['users']));
        self::assertSame(0, $this->users->findAdminPage('%', AdminUserSort::Newest, 0, 50)['total']);
    }

    /**
     * @return list<?int>
     */
    private function ids(string $search, AdminUserSort $sort): array
    {
        return array_map(
            static fn (User $user): ?int => $user->getId(),
            $this->users->findAdminPage($search, $sort, 0, 50)['users'],
        );
    }

    /**
     * @return array{int, string}
     */
    private function stored(int $id): array
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT BLASTACTIVE, BLASTACTIVEVIA FROM BUSER WHERE BID = :id', ['id' => $id]);
        self::assertIsArray($row);

        return [(int) $row['BLASTACTIVE'], (string) $row['BLASTACTIVEVIA']];
    }

    private function persistUser(string $localPart): User
    {
        $user = (new User())
            ->setMail($localPart.'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('last-active-'.uniqid())
            ->setUserLevel('NEW');
        $user->setCreated(date('YmdHis'));
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
