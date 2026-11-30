<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Auth\TokenService;
use App\Service\Billing\PayFirst\PayFirstConfig;
use App\Tests\Trait\AuthenticatedTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Integration tests for ProfileController.
 */
class ProfileControllerTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private $client;
    private $em;
    private $user;
    private $token;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get('doctrine')->getManager();

        // Create test user (local auth, not OAuth)
        $this->user = new User();
        $this->user->setMail('profiletest@example.com');
        $this->user->setPw(password_hash('OldPass123!', PASSWORD_BCRYPT));
        $this->user->setUserLevel('PRO');
        $this->user->setProviderId('local'); // Local auth = can change password
        $this->user->setCreated(date('YmdHis'));
        $this->user->setUserDetails([
            'firstName' => 'John',
            'lastName' => 'Doe',
            'language' => 'en',
        ]);

        $this->em->persist($this->user);
        $this->em->flush();

        // Generate access token using TokenService
        $this->token = $this->authenticateClient($this->client, $this->user);
    }

    protected function tearDown(): void
    {
        if ($this->user) {
            // Get a fresh entity manager if the current one is closed
            if (!$this->em || !$this->em->isOpen()) {
                self::bootKernel();
                $this->em = self::getContainer()->get('doctrine')->getManager();
            }

            // Find the user again if it's detached
            $user = $this->em->find(User::class, $this->user->getId());
            if ($user) {
                $this->em->remove($user);
                $this->em->flush();
            }
        }

        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testGetProfileWithoutAuth(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request('GET', '/api/v1/profile');

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testGetProfileWithAuth(): void
    {
        $this->client->request(
            'GET',
            '/api/v1/profile',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]
        );

        $this->assertResponseIsSuccessful();

        $responseData = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertArrayHasKey('success', $responseData);
        $this->assertTrue($responseData['success']);

        $this->assertArrayHasKey('profile', $responseData);
        $profile = $responseData['profile'];

        $this->assertEquals('profiletest@example.com', $profile['email']);
        $this->assertEquals('John', $profile['firstName']);
        $this->assertEquals('Doe', $profile['lastName']);
        $this->assertEquals('en', $profile['language']);
    }

    public function testUpdateProfileWithoutAuth(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request(
            'PUT',
            '/api/v1/profile',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['firstName' => 'Jane'])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTheEmailKeywordEndpointNamesTheConfiguredBaseAddress(): void
    {
        $this->client->request(
            'GET',
            '/api/v1/profile/email-keyword',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]
        );

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('smart@synaplan.net', $data['baseAddress']);
    }

    public function testClearingTheEmailKeywordRemovesItFromTheProfile(): void
    {
        $this->user->setUserDetails([...$this->user->getUserDetails(), 'email_keyword' => 'sales']);
        $this->em->flush();

        $this->client->request(
            'PUT',
            '/api/v1/profile/email-keyword',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode(['keyword' => ''])
        );

        $this->assertResponseIsSuccessful();
        $this->em->refresh($this->user);
        $this->assertArrayNotHasKey('email_keyword', $this->user->getUserDetails());
        $this->assertSame('John', $this->user->getUserDetails()['firstName'] ?? null);
    }

    public function testUpdateProfileWithAuth(): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode([
                'firstName' => 'Jane',
                'lastName' => 'Smith',
                'phone' => '+4915112345678',
                'city' => 'Berlin',
            ])
        );

        $this->assertResponseIsSuccessful();

        $responseData = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertArrayHasKey('success', $responseData);
        $this->assertTrue($responseData['success']);

        // Verify changes were saved
        $this->em->refresh($this->user);
        $details = $this->user->getUserDetails();

        $this->assertEquals('Jane', $details['firstName']);
        $this->assertEquals('Smith', $details['lastName']);
        $this->assertEquals('+4915112345678', $details['phone']);
        $this->assertEquals('Berlin', $details['city']);
    }

    public function testUpdateProfileWithInvalidJson(): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            'invalid json'
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testChangePasswordWithoutAuth(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->request(
            'PUT',
            '/api/v1/profile/password',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'currentPassword' => 'OldPass123!',
                'newPassword' => 'NewPass456!',
            ])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testChangePasswordWithCorrectCurrentPassword(): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile/password',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode([
                'currentPassword' => 'OldPass123!',
                'newPassword' => 'NewSecurePass456!',
            ])
        );

        $this->assertResponseIsSuccessful();

        $responseData = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertArrayHasKey('success', $responseData);
        $this->assertTrue($responseData['success']);
    }

    public function testChangePasswordWithIncorrectCurrentPassword(): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile/password',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode([
                'currentPassword' => 'WrongPassword',
                'newPassword' => 'NewPass456!',
            ])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testChangePasswordWithTooShortPassword(): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile/password',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode([
                'currentPassword' => 'OldPass123!',
                'newPassword' => 'Short1',
            ])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testChangePasswordWithWeakPassword(): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile/password',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode([
                'currentPassword' => 'OldPass123!',
                'newPassword' => 'alllowercase',
            ])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testChangePasswordWithMissingFields(): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile/password',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode([
                'currentPassword' => 'OldPass123!',
                // Missing newPassword
            ])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testAPasswordlessAccountCanSetOneWhilePayFirstIsOn(): void
    {
        $_ENV['MAILER_DSN'] = 'null://default';
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue(0, PayFirstConfig::CONFIG_GROUP, PayFirstConfig::KEY, 'true');
        $this->em->flush();

        $user = new User();
        $user->setMail('nopw-'.bin2hex(random_bytes(3)).'@example.com');
        $user->setUserLevel('PRO');
        $user->setProviderId('local');
        $user->setEmailVerified(true);
        $user->setCreated(date('YmdHis'));
        $this->em->persist($user);
        $this->em->flush();
        $token = static::getContainer()->get(TokenService::class)->generateAccessToken($user);
        $this->client->getCookieJar()->clear();

        $this->client->request(
            'POST',
            '/api/v1/profile/password/initial',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'text/plain'],
            'not-json'
        );
        $this->assertResponseStatusCodeSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE);

        $this->client->request(
            'POST',
            '/api/v1/profile/password/initial',
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'],
            json_encode(['newPassword' => 'NewSecure1'], JSON_THROW_ON_ERROR)
        );

        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $fresh = $this->em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $fresh);
        self::assertTrue($fresh->canChangePassword());
        $this->em->remove($fresh);
        $this->em->flush();
        $config->setValue(0, PayFirstConfig::CONFIG_GROUP, PayFirstConfig::KEY, 'false');
        $this->em->flush();
    }

    public function testANewSignInEmailIsNotStoredBeforeItsLinkIsOpened(): void
    {
        $this->user->setUserLevel('ADMIN');
        $this->user->setEmailVerified(true);
        $this->em->flush();

        $this->putProfile([
            'email' => 'Admin.New@Example.com',
            'currentPassword' => 'OldPass123!',
            'firstName' => 'Ada',
        ]);

        $this->assertResponseIsSuccessful();
        $payload = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('profiletest@example.com', $payload['email']);
        $this->assertSame('admin.new@example.com', $payload['pendingEmail']);

        $this->em->refresh($this->user);
        $this->assertSame('profiletest@example.com', $this->user->getMail());
        $this->assertTrue($this->user->isEmailVerified());
        $this->assertSame('Ada', $this->user->getUserDetails()['firstName']);
        $this->assertSame('ADMIN', $this->user->getUserLevel());

        $this->client->request('DELETE', '/api/v1/profile/email-change', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        $this->assertResponseIsSuccessful();
    }

    public function testUnchangedEmailDoesNotRequirePassword(): void
    {
        $this->putProfile([
            'email' => 'ProfileTest@Example.com',
            'firstName' => 'Jane',
        ]);

        $this->assertResponseIsSuccessful();
        $this->em->refresh($this->user);
        $this->assertSame('profiletest@example.com', $this->user->getMail());
        $this->assertSame('Jane', $this->user->getUserDetails()['firstName']);
    }

    public function testEmailChangeWithWrongPasswordSavesNothing(): void
    {
        $this->putProfile([
            'email' => 'other@example.com',
            'currentPassword' => 'WrongPass123!',
            'firstName' => 'ShouldNotStick',
            'timezone' => 'Asia/Kolkata',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $payload = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('email_password_incorrect', $payload['error']);

        $this->em->refresh($this->user);
        $this->assertSame('profiletest@example.com', $this->user->getMail());
        $this->assertSame('John', $this->user->getUserDetails()['firstName']);
        $this->assertArrayNotHasKey('timezone', $this->user->getUserDetails());
    }

    public function testEmailChangeRequiresCurrentPassword(): void
    {
        $this->putProfile([
            'email' => 'other@example.com',
            'firstName' => 'ShouldNotStick',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $payload = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('email_password_required', $payload['error']);
        $this->em->refresh($this->user);
        $this->assertSame('John', $this->user->getUserDetails()['firstName']);
    }

    public function testEmailChangeRejectsAddressAlreadyInUse(): void
    {
        $other = new User();
        $other->setMail('Taken@Example.com');
        $other->setPw(password_hash('OtherPass123!', PASSWORD_BCRYPT));
        $other->setUserLevel('NEW');
        $other->setProviderId('local');
        $other->setCreated(date('YmdHis'));
        $other->setUserDetails([]);
        $this->em->persist($other);
        $this->em->flush();

        try {
            $this->putProfile([
                'email' => 'taken@example.com',
                'currentPassword' => 'OldPass123!',
                'firstName' => 'ShouldNotStick',
            ]);

            $this->assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
            $payload = json_decode($this->client->getResponse()->getContent(), true);
            $this->assertSame('email_taken', $payload['error']);
            $this->em->refresh($this->user);
            $this->assertSame('profiletest@example.com', $this->user->getMail());
            $this->assertSame('John', $this->user->getUserDetails()['firstName']);
        } finally {
            $this->removeUser($other);
        }
    }

    public function testExternalAuthCannotChangeSignInEmail(): void
    {
        $external = new User();
        $external->setMail('google-user@example.com');
        $external->setPw(null);
        $external->setUserLevel('PRO');
        $external->setProviderId('google');
        $external->setCreated(date('YmdHis'));
        $external->setUserDetails(['firstName' => 'Grace']);
        $this->em->persist($external);
        $this->em->flush();
        $token = $this->authenticateClient($this->client, $external);

        try {
            $this->client->request(
                'PUT',
                '/api/v1/profile',
                [],
                [],
                [
                    'HTTP_AUTHORIZATION' => 'Bearer '.$token,
                    'CONTENT_TYPE' => 'application/json',
                ],
                json_encode([
                    'email' => 'grace-new@example.com',
                    'currentPassword' => 'OldPass123!',
                    'firstName' => 'ShouldNotStick',
                ])
            );

            $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
            $payload = json_decode($this->client->getResponse()->getContent(), true);
            $this->assertSame('email_managed', $payload['error']);
            $this->em->refresh($external);
            $this->assertSame('google-user@example.com', $external->getMail());
            $this->assertSame('Grace', $external->getUserDetails()['firstName']);
        } finally {
            $this->removeUser($external);
        }
    }

    public function testInvalidTimezoneSavesNothing(): void
    {
        $this->putProfile([
            'timezone' => 'Not/AZone',
            'firstName' => 'ShouldNotStick',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $payload = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('timezone_invalid', $payload['error']);
        $this->em->refresh($this->user);
        $this->assertSame('John', $this->user->getUserDetails()['firstName']);
    }

    public function testStoredEmailIsCanonicalizedWithoutAPassword(): void
    {
        $this->user->setMail('ProfileTest@Example.com');
        $this->em->flush();

        $this->putProfile([
            'email' => ' profiletest@example.com ',
            'firstName' => 'Jane',
        ]);

        $this->assertResponseIsSuccessful();
        $this->em->refresh($this->user);
        $this->assertSame('profiletest@example.com', $this->user->getMail());
        $this->assertSame('Jane', $this->user->getUserDetails()['firstName']);
    }

    public function testReservedProcessorEmailIsRejected(): void
    {
        $this->putProfile([
            'email' => 'Guest-Processor@synaplan.internal',
            'currentPassword' => 'OldPass123!',
            'firstName' => 'ShouldNotStick',
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $payload = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('email_reserved', $payload['error']);
        $this->em->refresh($this->user);
        $this->assertSame('profiletest@example.com', $this->user->getMail());
        $this->assertSame('John', $this->user->getUserDetails()['firstName']);
    }

    public function testOffsetAndAbbreviationTimezonesAreRejected(): void
    {
        foreach (['+05:45', 'CST'] as $timezone) {
            $this->putProfile([
                'timezone' => $timezone,
                'firstName' => 'ShouldNotStick',
            ]);

            $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
            $payload = json_decode($this->client->getResponse()->getContent(), true);
            $this->assertSame('timezone_invalid', $payload['error']);
        }

        $this->em = $this->client->getContainer()->get('doctrine')->getManager();
        $user = $this->em->find(User::class, $this->user->getId());
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('John', $user->getUserDetails()['firstName']);
        $this->assertArrayNotHasKey('timezone', $user->getUserDetails());
    }

    public function testBackwardCompatibleTimezoneAliasIsStored(): void
    {
        $alias = $this->backwardCompatibleTimezone();
        if (null === $alias) {
            $this->markTestSkipped('This PHP build lists no backward-compatible timezone links.');
        }

        $this->putProfile([
            'timezone' => $alias,
        ]);

        $this->assertResponseIsSuccessful();
        $this->em->refresh($this->user);
        $this->assertSame($alias, $this->user->getUserDetails()['timezone']);
    }

    /**
     * Prefer Asia/Calcutta when this PHP still lists it. GitHub's PHP build
     * follows system tzdata, which drops that legacy link without tzdata-legacy.
     */
    private function backwardCompatibleTimezone(): ?string
    {
        $preferred = 'Asia/Calcutta';
        $withLinks = array_fill_keys(\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
        if (isset($withLinks[$preferred])) {
            return $preferred;
        }

        $canonical = array_fill_keys(\DateTimeZone::listIdentifiers(), true);
        foreach (array_keys($withLinks) as $identifier) {
            if (!isset($canonical[$identifier])) {
                return $identifier;
            }
        }

        return null;
    }

    public function testFractionalHourTimezoneIsStored(): void
    {
        $this->putProfile([
            'timezone' => 'Asia/Kathmandu',
        ]);

        $this->assertResponseIsSuccessful();
        $this->em->refresh($this->user);
        $this->assertSame('Asia/Kathmandu', $this->user->getUserDetails()['timezone']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function putProfile(array $payload): void
    {
        $this->client->request(
            'PUT',
            '/api/v1/profile',
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
                'CONTENT_TYPE' => 'application/json',
            ],
            json_encode($payload)
        );
    }

    private function removeUser(User $user): void
    {
        if (!$this->em->isOpen()) {
            return;
        }

        $managed = $this->em->find(User::class, $user->getId());
        if ($managed instanceof User) {
            $this->em->remove($managed);
            $this->em->flush();
        }
    }
}
