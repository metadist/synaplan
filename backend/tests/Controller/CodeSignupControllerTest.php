<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\SignupCode;
use App\Entity\User;
use App\Message\ProvisionDefaultUserPluginsMessage;
use App\Model\AccountOrigin;
use App\Repository\ConfigRepository;
use App\Repository\SignupCodeRepository;
use App\Service\Auth\RegistrationConfig;
use App\Service\Auth\SignupBlockedException;
use App\Service\Auth\SignupEdge;
use App\Service\Auth\SignupPauseSwitch;
use App\Service\Auth\TokenService;
use App\Service\Billing\PayFirst\PayFirstConfig;
use App\Service\Iam\UserDeletionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;

/**
 * PF5: an invitation code opens an account when the link is used, at the
 * code's tier, with no password. Nothing exists before the link is opened.
 * An address that already has an account is signed in and the code stays.
 */
final class CodeSignupControllerTest extends WebTestCase
{
    private const DOMAIN = '@code-signup.synaplan.internal';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $ip;
    private ?string $previousMailerDsn = null;
    private ?string $previousEdgeRequire = null;

    /** @var list<string> */
    private array $previousProxies = [];

    private int $previousHeaderSet = 0;

    /** @var list<int> */
    private array $codeIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->ip = '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
        $this->previousMailerDsn = $_ENV['MAILER_DSN'] ?? null;
        $this->previousEdgeRequire = $_ENV[SignupEdge::ENV_REQUIRE] ?? null;
        $this->previousProxies = Request::getTrustedProxies();
        $this->previousHeaderSet = Request::getTrustedHeaderSet();
        unset($_ENV[SignupEdge::ENV_REQUIRE]);
        $_ENV['MAILER_DSN'] = 'null://default';
        $this->removeTestUsers();
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->previousProxies, $this->previousHeaderSet);
        if (null === $this->previousEdgeRequire) {
            unset($_ENV[SignupEdge::ENV_REQUIRE]);
        } else {
            $_ENV[SignupEdge::ENV_REQUIRE] = $this->previousEdgeRequire;
        }
        $this->removeTestUsers();
        $conn = $this->em->getConnection();
        foreach ($this->codeIds as $id) {
            $conn->executeStatement('DELETE FROM BSIGNUP_CODE_USES WHERE BCODEID = ?', [$id]);
            $conn->executeStatement('DELETE FROM BSIGNUP_CODES WHERE BID = ?', [$id]);
        }
        if (null === $this->previousMailerDsn) {
            unset($_ENV['MAILER_DSN']);
        } else {
            $_ENV['MAILER_DSN'] = $this->previousMailerDsn;
        }
        foreach ([[PayFirstConfig::CONFIG_GROUP, PayFirstConfig::KEY], [RegistrationConfig::CONFIG_GROUP, RegistrationConfig::KEY_ENABLED], [SignupPauseSwitch::CONFIG_GROUP, SignupPauseSwitch::KEY_PAUSED]] as [$group, $setting]) {
            $conn->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [$group, $setting]);
        }
        parent::tearDown();
    }

    public function testAbsentUntilPayFirstIsOn(): void
    {
        $this->post(['email' => $this->address(), 'code' => 'NOPE2345WXYZ']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('CODE_SIGNUP_OFF', $this->json()['code']);
    }

    public function testTheLinkCreatesOneAccountAtTheCodesTier(): void
    {
        $this->switchOn();
        [$plain, $codeId] = $this->code('PRO', 1);
        $email = $this->address();

        $this->post(['email' => $email, 'code' => $plain]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['mail' => $email]), 'Nothing exists before the link is opened.');
        $secret = $this->secretFromMail();

        $this->postConsume($secret);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['created']);
        self::assertContains(TokenService::ACCESS_COOKIE, array_map(static fn ($c) => $c->getName(), $this->client->getResponse()->headers->getCookies()));
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['mail' => $email]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame('PRO', $user->getUserLevel());
        self::assertTrue($user->isEmailVerified());
        self::assertSame('', (string) $user->getPw(), 'The account has no password.');
        self::assertSame(AccountOrigin::Signup, $user->getOrigin());
        self::assertSame('code', $user->getOriginRef());
        self::assertSame(1, $this->uses($codeId));
        $this->assertDefaultPluginsQueued((int) $user->getId());

        $this->postConsume($secret);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('CODE_SIGNUP_INVALID', $this->json()['code']);
        self::assertSame(1, $this->countUsers($email));
    }

    public function testAnExistingAddressIsSignedInAndTheCodeStays(): void
    {
        $this->switchOn();
        [$plain, $codeId] = $this->code('TEAM', 1);
        $email = $this->address();
        $this->user($email);

        $this->post(['email' => strtoupper($email), 'code' => $plain]);
        self::assertResponseIsSuccessful();

        $this->postConsume($this->secretFromMail());
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['created']);
        self::assertSame(0, $this->uses($codeId));
        self::assertSame(1, $this->countUsers($email));
        $this->em->clear();
        self::assertTrue($this->em->getRepository(User::class)->findOneBy(['mail' => $email])?->isEmailVerified());
    }

    public function testAnOrganisationAccountGetsNoLocalSessionAndTheCodeStays(): void
    {
        $this->switchOn();
        [$plain, $codeId] = $this->code('PRO', 1);
        $email = $this->address();
        $this->user($email, 'keycloak');

        $this->post(['email' => $email, 'code' => $plain]);
        $this->postConsume($this->secretFromMail());

        self::assertResponseStatusCodeSame(400);
        self::assertSame('CODE_SIGNUP_EXTERNAL', $this->json()['code']);
        self::assertNotContains(TokenService::ACCESS_COOKIE, array_map(static fn ($c) => $c->getName(), $this->client->getResponse()->headers->getCookies()));
        self::assertSame(0, $this->uses($codeId));
    }

    public function testAnInvalidCodeIsRefusedAndSendsNothing(): void
    {
        $this->switchOn();

        $this->post(['email' => $this->address(), 'code' => 'NOTACODE2345']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('SIGNUP_CODE_INVALID', $this->json()['code']);
        self::assertEmailCount(0);
    }

    public function testAPlainTextPostCannotPlantASession(): void
    {
        $this->switchOn();
        [$plain] = $this->code('PRO', 1);
        $this->post(['email' => $this->address(), 'code' => $plain]);
        $secret = $this->secretFromMail();

        $this->client->request('POST', '/api/v1/auth/code-signup/consume', [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => $this->ip], json_encode(['token' => $secret], JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(415);
        self::assertNotContains(TokenService::ACCESS_COOKIE, array_map(static fn ($c) => $c->getName(), $this->client->getResponse()->headers->getCookies()));
    }

    public function testALinkStillOpensTheAccountAfterPayFirstIsTurnedOff(): void
    {
        $this->switchOn();
        [$plain] = $this->code('BUSINESS', 1);
        $email = $this->address();
        $this->post(['email' => $email, 'code' => $plain]);
        $secret = $this->secretFromMail();
        $this->em->getConnection()->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [PayFirstConfig::CONFIG_GROUP, PayFirstConfig::KEY]);

        $this->postConsume($secret);

        self::assertResponseIsSuccessful();
        self::assertSame('BUSINESS', $this->em->getRepository(User::class)->findOneBy(['mail' => $email])?->getUserLevel());
    }

    public function testOffWithoutAMailTransport(): void
    {
        $this->switchOn();
        $_ENV['MAILER_DSN'] = 'null://null';

        $this->post(['email' => $this->address(), 'code' => 'NOPE2345WXYZ']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testRequestsForOneAddressAreLimited(): void
    {
        $this->switchOn();
        $email = $this->address();
        for ($i = 0; $i < 5; ++$i) {
            $this->post(['email' => $email, 'code' => 'NOPE2345WXYZ']);
            self::assertResponseStatusCodeSame(400);
        }

        $this->post(['email' => $email, 'code' => 'NOPE2345WXYZ']);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('CODE_SIGNUP_RATE_LIMITED', $this->json()['code']);
    }

    public function testEdgeRequirementRefusesNewCodeAccountPreservesLinkAndAllowsExistingAccount(): void
    {
        $this->switchOn();
        $_ENV[SignupEdge::ENV_REQUIRE] = 'true';
        Request::setTrustedProxies(['10.0.0.8', '104.16.0.0/13'], Request::HEADER_X_FORWARDED_FOR);

        [$plain, $codeId] = $this->code('PRO', 1);
        $newEmail = $this->address();
        $this->post(['email' => $newEmail, 'code' => $plain]);
        $newSecret = $this->secretFromMail();

        // Direct connection (skipping Cloudflare) cannot create a new account and does not burn the link or code.
        $this->postConsume($newSecret);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(SignupBlockedException::CODE_EDGE_REQUIRED, $this->json()['code']);
        self::assertSame(0, $this->countUsers($newEmail));
        self::assertSame(0, $this->uses($codeId));

        // The same link still opens the account once accessed through the public Cloudflare edge.
        $this->client->request(
            'POST',
            '/api/v1/auth/code-signup/consume',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'REMOTE_ADDR' => '10.0.0.8',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.10, 104.16.1.1',
                'HTTP_CF_CONNECTING_IP' => '203.0.113.10',
            ],
            json_encode(['token' => $newSecret], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['created']);
        self::assertSame(1, $this->uses($codeId));

        // An existing account still signs in even when skipping the public edge.
        [$secondPlain, $secondCodeId] = $this->code('TEAM', 1);
        $existingEmail = $this->address();
        $this->user($existingEmail);
        $this->post(['email' => $existingEmail, 'code' => $secondPlain]);
        $existingSecret = $this->secretFromMail();

        $this->postConsume($existingSecret);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['created']);
        self::assertSame(0, $this->uses($secondCodeId));
    }

    public function testSignUpSwitchedOffRefusesTheCodeAndALinkMailedBeforeOpensNoAccount(): void
    {
        $this->switchOn();
        [$plain, $codeId] = $this->code('PRO', 2);
        $mailed = $this->address();
        $this->post(['email' => $mailed, 'code' => $plain]);
        $secret = $this->secretFromMail();

        $this->setting(RegistrationConfig::CONFIG_GROUP, RegistrationConfig::KEY_ENABLED, 'false');

        $this->post(['email' => $this->address(), 'code' => $plain]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('CODE_SIGNUP_OFF', $this->json()['code']);

        $this->postConsume($secret);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(SignupBlockedException::CODE_CLOSED, $this->json()['code']);
        self::assertSame(0, $this->countUsers($mailed));
        self::assertSame(0, $this->uses($codeId));

        // Switched on again while the link is still valid, the same link opens the account.
        $this->setting(RegistrationConfig::CONFIG_GROUP, RegistrationConfig::KEY_ENABLED, 'true');
        $this->postConsume($secret);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['created']);
        self::assertSame(1, $this->uses($codeId));
    }

    public function testSignUpSwitchedOffStillSignsInAnAddressThatHasAnAccount(): void
    {
        $this->switchOn();
        [$plain, $codeId] = $this->code('TEAM', 1);
        $email = $this->address();
        $this->user($email);
        $this->post(['email' => $email, 'code' => $plain]);
        $secret = $this->secretFromMail();
        $this->setting(RegistrationConfig::CONFIG_GROUP, RegistrationConfig::KEY_ENABLED, 'false');

        $this->postConsume($secret);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->json()['created']);
        self::assertSame(0, $this->uses($codeId));
    }

    /**
     * The operator's pause stops strangers, not a person an administrator
     * invited (712bf3704); only switching sign-up off closes this door.
     */
    public function testAPauseDoesNotStopAnInvitationCode(): void
    {
        $this->switchOn();
        $this->setting(SignupPauseSwitch::CONFIG_GROUP, SignupPauseSwitch::KEY_PAUSED, 'true');
        [$plain, $codeId] = $this->code('PRO', 1);
        $email = $this->address();

        $this->post(['email' => $email, 'code' => $plain]);
        self::assertResponseIsSuccessful();
        $this->postConsume($this->secretFromMail());

        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['created']);
        self::assertSame(1, $this->uses($codeId));
    }

    private function switchOn(): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, PayFirstConfig::CONFIG_GROUP, PayFirstConfig::KEY, 'true');
        $this->em->flush();
    }

    private function setting(string $group, string $key, string $value): void
    {
        static::getContainer()->get(ConfigRepository::class)->setValue(0, $group, $key, $value);
        $this->em->flush();
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function code(string $level, int $maxUses): array
    {
        $plain = SignupCodeRepository::generateCode();
        $code = (new SignupCode())
            ->setCodeHash(SignupCodeRepository::hash($plain))
            ->setPrefix(substr($plain, 0, SignupCode::PREFIX_LENGTH))
            ->setLabel('Code signup test')
            ->setLevel($level)
            ->setMaxUses($maxUses)
            ->setActive(true)
            ->setCreatedBy(1);
        static::getContainer()->get(SignupCodeRepository::class)->save($code);
        $id = (int) $code->getId();
        $this->codeIds[] = $id;

        return [$plain, $id];
    }

    private function user(string $email, string $providerId = 'local'): void
    {
        $user = (new User())->setMail($email)->setType('WEB')->setProviderId($providerId)->setUserLevel('NEW');
        $user->setCreated(date('Y-m-d H:i:s'));
        $this->em->persist($user);
        $this->em->flush();
    }

    private function assertDefaultPluginsQueued(int $userId): void
    {
        $transport = static::getContainer()->get('messenger.transport.async_index');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $matched = false;
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            $matched = $matched || ($message instanceof ProvisionDefaultUserPluginsMessage
                && $message->getUserId() === $userId
                && ProvisionDefaultUserPluginsMessage::REASON_EMAIL_VERIFIED === $message->getReason());
        }
        self::assertTrue($matched, 'A new local account is verified after insert, so its default plugins are queued.');
    }

    private function secretFromMail(): string
    {
        // Symfony 8.2 keeps every mail of the test. The link just sent is the latest.
        $sent = self::getMailerMessages();
        $mail = $sent[count($sent) - 1] ?? null;
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame(1, preg_match('#/start/code\?token=([0-9a-f]{64})#', (string) $mail->getHtmlBody(), $m));

        return $m[1];
    }

    private function uses(int $codeId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT BUSES FROM BSIGNUP_CODES WHERE BID = ?', [$codeId]);
    }

    private function countUsers(string $email): int
    {
        return count($this->em->getRepository(User::class)->findBy(['mail' => $email]));
    }

    private function address(): string
    {
        return 'ada'.bin2hex(random_bytes(4)).self::DOMAIN;
    }

    /**
     * @param array<string, string> $body
     */
    private function post(array $body): void
    {
        $this->client->request('POST', '/api/v1/auth/code-signup', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $this->ip], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function postConsume(string $secret): void
    {
        $this->client->request('POST', '/api/v1/auth/code-signup/consume', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $this->ip], json_encode(['token' => $secret], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);

        return $payload;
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
