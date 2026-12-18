<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\AuditLogEntry;
use App\Entity\User;
use App\Model\ManagedAccount;
use App\Service\Iam\ManagedAccountGuard;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An administrator confirms a change to an account its sign-in manages:
 * the request names the account in X-Synaplan-Confirm-Managed. A local
 * account and a script with an API key keep the answer they had before.
 */
final class AdminManagedAccountConfirmTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $tag;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->tag = 'managed-'.bin2hex(random_bytes(4));
    }

    public function testAChangeToAManagedAccountWaitsForTheConfirmationOfThatAccount(): void
    {
        $admin = $this->user('admin', 'ADMIN', 'local');
        $managed = $this->user('sso', 'NEW', 'keycloak');
        $other = $this->user('other', 'NEW', 'keycloak');
        $this->authenticateClient($this->client, $admin);

        $this->changeLevel($managed, 'PRO');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('MANAGED_ACCOUNT', $this->json()['code']);
        self::assertSame($managed->getId(), $this->json()['userId']);
        self::assertStringContainsString(ManagedAccount::CONFIRM_HEADER, (string) $this->json()['error']);
        self::assertSame('NEW', $this->levelOf($managed));

        $this->changeLevel($managed, 'PRO', (string) $other->getId());
        self::assertResponseStatusCodeSame(409);
        self::assertSame('NEW', $this->levelOf($managed));
        self::assertSame([], $this->auditRows($managed));

        $this->changeLevel($managed, 'PRO', (string) $managed->getId());
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('PRO', $this->levelOf($managed));

        $rows = $this->auditRows($managed);
        self::assertCount(1, $rows);
        self::assertSame($admin->getId(), $rows[0]->getActorId());
        self::assertSame(
            ['action' => 'level', 'email' => $managed->getMail(), 'via' => 'confirmed'],
            $rows[0]->getSubject(),
        );
    }

    public function testALocalAccountNeedsNoHeaderAndWritesNoSuchRow(): void
    {
        $admin = $this->user('admin', 'ADMIN', 'local');
        $local = $this->user('local', 'NEW', 'local');
        $this->authenticateClient($this->client, $admin);

        $this->changeLevel($local, 'PRO');

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('PRO', $this->levelOf($local));
        self::assertSame([], $this->auditRows($local));
    }

    public function testAScriptWithAnApiKeyKeepsTodaysAnswerAndIsAudited(): void
    {
        $admin = $this->user('admin', 'ADMIN', 'local');
        $managed = $this->user('sso', 'NEW', 'keycloak');
        $secret = $this->apiKey($admin);

        $this->client->request('PATCH', '/api/v1/admin/users/'.$managed->getId().'/level', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_API_KEY' => $secret,
        ], content: '{"level":"PRO"}');

        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertSame('PRO', $this->levelOf($managed));
        $rows = $this->auditRows($managed);
        self::assertCount(1, $rows);
        self::assertSame('api_key', $rows[0]->getSubject()['via'] ?? null);
    }

    public function testAConfirmedChangeThatFailsLeavesNoRow(): void
    {
        $admin = $this->user('admin', 'ADMIN', 'local');
        $managed = $this->user('sso', 'NEW', 'keycloak');
        $this->authenticateClient($this->client, $admin);

        $this->changeLevel($managed, 'NOT-A-LEVEL', (string) $managed->getId());

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->auditRows($managed));
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function guardedRoutes(): iterable
    {
        yield 'level' => ['PATCH', '/api/v1/admin/users/{id}/level', '{"level":"PRO"}'];
        yield 'remove the admin grant' => ['DELETE', '/api/v1/admin/users/{id}/grants/admin', null];
        yield 'mark verified' => ['POST', '/api/v1/admin/users/{id}/verify', null];
        yield 'resend verification' => ['POST', '/api/v1/admin/users/{id}/resend-verification', null];
        yield 'delete' => ['DELETE', '/api/v1/admin/users/{id}', null];
        yield 'status' => ['PATCH', '/api/v1/admin/moderation/users/{id}/status', '{"status":"suspended"}'];
    }

    #[DataProvider('guardedRoutes')]
    public function testEveryGuardedRouteRefusesAnUnconfirmedChangeAndChangesNothing(string $method, string $path, ?string $body): void
    {
        $admin = $this->user('admin', 'ADMIN', 'local');
        $managed = $this->user('sso', 'NEW', 'keycloak');
        $managed->setEmailVerified(false);
        $this->em->flush();
        $id = (int) $managed->getId();
        $this->authenticateClient($this->client, $admin);

        $this->client->request($method, str_replace('{id}', (string) $id, $path), server: ['CONTENT_TYPE' => 'application/json'], content: $body);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('MANAGED_ACCOUNT', $this->json()['code']);
        $this->em->clear();
        $after = $this->em->find(User::class, $id);
        self::assertInstanceOf(User::class, $after);
        self::assertSame('NEW', $after->getUserLevel());
        self::assertFalse($after->isEmailVerified());
        self::assertSame('active', $after->getAccountStatus());
    }

    private function changeLevel(User $target, string $level, ?string $confirm = null): void
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $confirm) {
            $server['HTTP_X_SYNAPLAN_CONFIRM_MANAGED'] = $confirm;
        }
        $this->client->request('PATCH', '/api/v1/admin/users/'.$target->getId().'/level', server: $server, content: (string) json_encode(['level' => $level]));
    }

    private function levelOf(User $user): string
    {
        $this->em->clear();
        $fresh = $this->em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh->getUserLevel();
    }

    /**
     * @return list<AuditLogEntry>
     */
    private function auditRows(User $target): array
    {
        return $this->em->getRepository(AuditLogEntry::class)->findBy([
            'action' => ManagedAccountGuard::AUDIT_ACTION,
            'resourceId' => (string) $target->getId(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function user(string $label, string $level, string $provider): User
    {
        $user = (new User())
            ->setMail($this->tag.'-'.$label.'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId($provider)
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function apiKey(User $owner): string
    {
        $secret = 'sk_'.bin2hex(random_bytes(20));
        $key = (new ApiKey())
            ->setOwner($owner)
            ->setKey($secret)
            ->setStatus('active')
            ->setName('Managed account script')
            ->setScopes(['*']);
        $this->em->persist($key);
        $this->em->flush();

        return $secret;
    }
}
