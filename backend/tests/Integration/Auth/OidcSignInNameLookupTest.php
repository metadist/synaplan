<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The query behind a session token that carries no subject: accounts by
 * the address or user name their last sign-in stored.
 */
final class OidcSignInNameLookupTest extends KernelTestCase
{
    private UserRepository $users;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->users = self::getContainer()->get(UserRepository::class);
    }

    public function testAnAccountIsFoundByWhatItsLastSignInStoredWithoutCase(): void
    {
        $tag = bin2hex(random_bytes(5));
        $byName = $this->account('grace-'.$tag.'@keycloak.local', ['oidc_username' => 'Grace-'.$tag]);
        $byMail = $this->account('ada.old-'.$tag.'@example.test', ['oidc_email' => 'ada.new-'.$tag.'@example.test']);
        // Its own address equals the name, but no sign-in stored it.
        $this->account('ada.new-'.$tag.'@example.test', []);
        // The same text nested deeper is not a sign-in name.
        $this->account('nested-'.$tag.'@example.test', ['profile' => ['oidc_username' => 'grace-'.$tag]]);

        self::assertSame([$byName->getId()], $this->ids('oidc_username', 'GRACE-'.$tag));
        self::assertSame([$byMail->getId()], $this->ids('oidc_email', 'Ada.New-'.$tag.'@example.test'));
        self::assertSame([], $this->ids('oidc_email', 'grace-'.$tag));
        self::assertSame([], $this->ids('oidc_username', ''));
        self::assertSame([], $this->ids('oidc_sub', 'grace-'.$tag), 'Only the two sign-in names are looked up.');
    }

    public function testTwoAccountsUnderOneNameAreBothReturned(): void
    {
        $tag = bin2hex(random_bytes(5));
        $first = $this->account('first-'.$tag.'@example.test', ['oidc_email' => 'shared-'.$tag.'@example.test']);
        $second = $this->account('second-'.$tag.'@example.test', ['oidc_email' => 'shared-'.$tag.'@example.test']);
        $this->account('third-'.$tag.'@example.test', ['oidc_email' => 'shared-'.$tag.'@example.test']);

        self::assertSame([$first->getId(), $second->getId()], $this->ids('oidc_email', 'shared-'.$tag.'@example.test'), 'Two are enough to know the name is not one account.');
    }

    public function testAStoredNullIsNotTheNameNull(): void
    {
        // A sign-in without a user name stores null. Older than the two
        // accounts really called "null", it must not take one of the two
        // places and hide that the name is not one account.
        $this->account('nobody-'.bin2hex(random_bytes(5)).'@example.test', ['oidc_username' => null, 'oidc_email' => null]);
        $first = $this->account('null-a-'.bin2hex(random_bytes(5)).'@example.test', ['oidc_username' => 'null']);
        $second = $this->account('null-b-'.bin2hex(random_bytes(5)).'@example.test', ['oidc_username' => 'NULL']);

        self::assertSame([$first->getId(), $second->getId()], $this->ids('oidc_username', 'null'));
        self::assertSame([], $this->ids('oidc_email', 'null'), 'No sign-in stored the address "null".');
    }

    /**
     * @return list<int|null>
     */
    private function ids(string $key, string $name): array
    {
        return array_map(static fn (User $user): ?int => $user->getId(), $this->users->findByOidcSignInName($key, $name));
    }

    /**
     * @param array<string, mixed> $details
     */
    private function account(string $mail, array $details): User
    {
        $user = new User();
        $user->setMail($mail);
        $user->setType('WEB');
        $user->setProviderId('keycloak');
        $user->setEmailVerified(true);
        $user->setCreated(date('Y-m-d H:i:s'));
        $user->setUserDetails($details);
        $user->setPaymentDetails([]);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }
}
