<?php

declare(strict_types=1);

namespace App\Tests\Integration\Iam;

use App\Entity\User;
use App\Model\AccountOrigin;
use App\Service\Admin\AdminPeopleAccountService;
use App\Service\Admin\AdminUserProvisioningService;
use App\Service\Chat\GuestSessionService;
use App\Service\Email\EmailChatService;
use App\Service\Iam\UserLifecycleService;
use App\Service\OidcUserService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every door that creates an account stores where it came from, and the
 * stored row reads back the same. The doors a unit test covers with mocks
 * (invitation code, pay-first, the first administrator, the social
 * sign-ups) are asserted there.
 */
final class AccountOriginDoorsTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnAccountAnAdministratorAddsNamesTheAdministrator(): void
    {
        $actor = self::getContainer()->get(UserLifecycleService::class)->createUser($this->address('actor'));

        $user = self::getContainer()->get(AdminPeopleAccountService::class)
            ->create($actor, $this->address('added'), 'Added', 'NEW', 'Origin-test-1', '203.0.113.7');

        $this->assertStored($user, AccountOrigin::Admin, (string) $actor->getId());
    }

    public function testAProvisionedAccountNamesItsIntegration(): void
    {
        $result = self::getContainer()->get(AdminUserProvisioningService::class)
            ->provision('nextcloud', 'origin-'.bin2hex(random_bytes(4)), $this->address('provisioned'));

        self::assertTrue($result['created']);
        $this->assertStored($result['user'], AccountOrigin::Provisioned, 'nextcloud');
    }

    public function testAnOidcAccountNamesItsIssuer(): void
    {
        $sub = 'origin-'.bin2hex(random_bytes(6));
        $user = self::getContainer()->get(OidcUserService::class)->findOrCreateFromClaims([
            'sub' => $sub,
            'email' => $sub.'@example.test',
            'email_verified' => true,
            'iss' => 'https://idp.example/realms/origin',
        ]);

        $this->assertStored($user, AccountOrigin::Oidc, 'https://idp.example/realms/origin');
    }

    public function testASecondSignInKeepsTheOrigin(): void
    {
        $sub = 'origin-'.bin2hex(random_bytes(6));
        $claims = ['sub' => $sub, 'email' => $sub.'@example.test', 'iss' => 'https://idp.example/realms/origin'];
        $oidc = self::getContainer()->get(OidcUserService::class);
        $first = $oidc->findOrCreateFromClaims($claims);
        $this->em->getConnection()->executeStatement(
            "UPDATE BUSER SET BORIGINREF = 'kept' WHERE BID = :id",
            ['id' => $first->getId()],
        );
        $this->em->clear();

        $again = $oidc->findOrCreateFromClaims($claims + ['iss' => 'https://other.example']);

        self::assertSame($first->getId(), $again->getId());
        $this->assertStored($again, AccountOrigin::Oidc, 'kept');
    }

    public function testAnEmailSenderAndAWhatsAppNumberAreChannelAccounts(): void
    {
        $channels = self::getContainer()->get(EmailChatService::class);

        $fromMail = $channels->findOrCreateUserFromEmail($this->address('mail-sender'));
        $fromPhone = $channels->findOrCreateUserFromPhone('+4915'.random_int(100000000, 999999999));

        self::assertTrue($fromMail['is_anonymous']);
        $this->assertStored($fromMail['user'], AccountOrigin::Channel, 'email');
        $this->assertStored($fromPhone['user'], AccountOrigin::Channel, 'whatsapp');
    }

    public function testTheGuestProcessorIsAChannelAccount(): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM BUSER WHERE BMAIL = :mail',
            ['mail' => GuestSessionService::PROCESSING_USER_EMAIL],
        );

        $user = self::getContainer()->get(GuestSessionService::class)->getProcessingUser();

        self::assertInstanceOf(User::class, $user);
        $this->assertStored($user, AccountOrigin::Channel, 'guest');
    }

    private function assertStored(User $user, AccountOrigin $origin, string $ref): void
    {
        self::assertSame($origin, $user->getOrigin());
        self::assertSame($ref, $user->getOriginRef());

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT BORIGIN, BORIGINREF FROM BUSER WHERE BID = :id',
            ['id' => $user->getId()],
        );
        self::assertSame(['BORIGIN' => $origin->value, 'BORIGINREF' => $ref], $row);
    }

    private function address(string $label): string
    {
        return 'origin-'.$label.'-'.bin2hex(random_bytes(4)).'@example.test';
    }
}
