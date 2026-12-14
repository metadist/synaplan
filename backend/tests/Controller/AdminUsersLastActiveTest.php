<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Repository\UserRepository;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * #3729: Admin → People → Users says when each account was last active and
 * how (a sign-in, an API key, another channel), and sorts by it.
 */
final class AdminUsersLastActiveTest extends WebTestCase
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
        $this->tag = 'last-active-'.bin2hex(random_bytes(4));
    }

    public function testAPasswordSignInIsTheAccountsLatestActivityInTheListAndInASearch(): void
    {
        $admin = $this->user('admin', 'ADMIN', 'AdminPass123!');
        $before = time();

        $this->client->request('POST', '/api/v1/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'email' => $admin->getMail(),
            'password' => 'AdminPass123!',
        ]));
        self::assertResponseIsSuccessful();

        $searched = $this->row($this->listUsers(['search' => $admin->getMail()]), $admin);
        self::assertGreaterThanOrEqual($before, $searched['lastActive']);
        self::assertLessThanOrEqual(time(), $searched['lastActive']);
        self::assertSame('web', $searched['lastActiveVia']);
        self::assertSame($searched['lastActive'], $this->row($this->listUsers([]), $admin)['lastActive']);
    }

    public function testAnApiKeyCallIsItsOwnersActivityAfterAnEarlierWebSignIn(): void
    {
        $admin = $this->user('admin', 'ADMIN');
        $owner = $this->user('api', 'PRO');
        static::getContainer()->get(UserRepository::class)->touchLastActive($owner, AccountActivityChannel::Web, time() - 3600);
        $secret = $this->persistKey($owner);
        $before = time();

        $this->client->request('GET', '/api/v1/chats', server: ['HTTP_X_API_KEY' => $secret]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $this->authenticateClient($this->client, $admin);
        $row = $this->row($this->listUsers(['search' => $owner->getMail()]), $owner);
        self::assertGreaterThanOrEqual($before, $row['lastActive']);
        self::assertSame('api', $row['lastActiveVia']);
    }

    public function testAnAccountThatWasNeverActiveIsNullAndSortsLastByActivityAndFirstByInactivity(): void
    {
        $admin = $this->user('admin', 'ADMIN');
        $never = $this->user('never', 'NEW');
        $active = $this->user('active', 'NEW');
        static::getContainer()->get(UserRepository::class)->touchLastActive($active, AccountActivityChannel::App, time() - 120);
        $this->authenticateClient($this->client, $admin);

        $byActivity = $this->listUsers(['search' => $this->tag, 'sort' => 'lastActive']);
        self::assertSame([$admin->getId(), $active->getId(), $never->getId()], array_column($byActivity['users'], 'id'));
        self::assertSame('app', $this->row($byActivity, $active)['lastActiveVia']);
        $neverRow = $this->row($byActivity, $never);
        self::assertNull($neverRow['lastActive']);
        self::assertNull($neverRow['lastActiveVia']);

        $byInactivity = $this->listUsers(['search' => $this->tag, 'sort' => 'inactive']);
        self::assertSame([$never->getId(), $active->getId(), $admin->getId()], array_column($byInactivity['users'], 'id'));
    }

    public function testACallAnAdministratorMakesAsAnotherAccountIsNotThatAccountsActivity(): void
    {
        $admin = $this->user('admin', 'ADMIN', 'AdminPass123!');
        $target = $this->user('target', 'NEW');
        $this->client->request('POST', '/api/v1/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'email' => $admin->getMail(),
            'password' => 'AdminPass123!',
        ]));
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/api/v1/admin/impersonate/'.$target->getId());
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful();
        self::assertSame($target->getId(), $this->json()['user']['id'] ?? null);

        self::assertSame(0, $this->storedLastActive($target));
        self::assertGreaterThan(0, $this->storedLastActive($admin));
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return array{users: list<array<string, mixed>>}
     */
    private function listUsers(array $query): array
    {
        $this->client->request('GET', '/api/v1/admin/users?'.http_build_query($query));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $body = $this->json();
        self::assertIsArray($body['users'] ?? null);

        return $body;
    }

    /**
     * @param array{users: list<array<string, mixed>>} $page
     *
     * @return array<string, mixed>
     */
    private function row(array $page, User $user): array
    {
        foreach ($page['users'] as $row) {
            if ($row['id'] === $user->getId()) {
                self::assertArrayHasKey('lastActive', $row);
                self::assertArrayHasKey('lastActiveVia', $row);

                return $row;
            }
        }
        self::fail('The list does not contain '.$user->getMail());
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

    private function storedLastActive(User $user): int
    {
        /** @var Connection $connection */
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');

        return (int) $connection->fetchOne('SELECT BLASTACTIVE FROM BUSER WHERE BID = ?', [$user->getId()]);
    }

    private function user(string $role, string $level, ?string $password = null): User
    {
        $user = (new User())
            ->setMail($this->tag.'-'.$role.'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('last-active-'.uniqid())
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        if (null !== $password) {
            $user->setPw(password_hash($password, PASSWORD_BCRYPT));
        }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function persistKey(User $owner): string
    {
        $secret = 'sk_'.bin2hex(random_bytes(20));
        $key = (new ApiKey())
            ->setOwner($owner)
            ->setKey($secret)
            ->setStatus('active')
            ->setName('Last active')
            ->setScopes(['*']);
        $this->em->persist($key);
        $this->em->flush();

        return $secret;
    }
}
