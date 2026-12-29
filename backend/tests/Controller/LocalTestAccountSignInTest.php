<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Model\AccountOrigin;
use App\Security\AccountAccess;
use App\Service\Auth\TokenService;
use App\Service\Iam\UserDeletionService;
use App\Service\Iam\UserLifecycleService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The password of a local test account is written in the documentation.
 * This suite runs in `test`, which is not a development install, so the
 * password door must refuse the account here the way production does.
 */
final class LocalTestAccountSignInTest extends WebTestCase
{
    private const DOMAIN = '@local-test-sign-in.synaplan.internal';
    private const PASSWORD = 'pro123';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->removeTestUsers();
    }

    protected function tearDown(): void
    {
        $this->removeTestUsers();
        parent::tearDown();
    }

    public function testTheRightPasswordOpensNoSessionOutsideADevelopmentInstall(): void
    {
        $this->account('seat'.self::DOMAIN, AccountOrigin::System, AccountOrigin::REF_LOCAL_TEST);

        $this->login('seat'.self::DOMAIN);

        self::assertResponseStatusCodeSame(403);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(AccountAccess::SUSPENDED, $body['code']);
        self::assertArrayNotHasKey('user', $body);
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        self::assertNull($this->client->getCookieJar()->get(TokenService::ACCESS_COOKIE));
        self::assertNull($this->client->getCookieJar()->get(TokenService::REFRESH_COOKIE));
    }

    public function testAnAccountAPersonMadeWithTheSamePasswordSignsIn(): void
    {
        $this->account('person'.self::DOMAIN, AccountOrigin::Signup, 'email');

        $this->login('person'.self::DOMAIN);

        self::assertResponseIsSuccessful();
        self::assertNotNull($this->client->getCookieJar()->get(TokenService::ACCESS_COOKIE));
    }

    private function account(string $email, AccountOrigin $origin, string $ref): User
    {
        return static::getContainer()->get(UserLifecycleService::class)->createUser(
            email: $email,
            plainPassword: self::PASSWORD,
            userLevel: 'PRO',
            emailVerified: true,
            origin: $origin,
            originRef: $ref,
        );
    }

    private function login(string $email): void
    {
        $this->client->request('POST', '/api/v1/auth/login', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'email' => $email,
            'password' => self::PASSWORD,
        ], JSON_THROW_ON_ERROR));
    }

    private function removeTestUsers(): void
    {
        $this->em->clear();
        $users = $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.mail LIKE :domain')->setParameter('domain', '%'.self::DOMAIN)
            ->getQuery()->getResult();
        foreach ($users as $user) {
            static::getContainer()->get(UserDeletionService::class)->deleteUser($user);
        }
    }
}
