<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Model\AccountOrigin;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Admin → People → Users says where each account came from, and lists the
 * accounts of one origin.
 */
final class AdminUsersOriginTest extends WebTestCase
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
        $this->tag = 'origin-list-'.bin2hex(random_bytes(4));
    }

    public function testAnAccountMadeInPeopleUsersReadsAdminWithTheAdministratorsId(): void
    {
        $admin = $this->user('admin', 'ADMIN', AccountOrigin::Setup, 'wizard');
        $this->authenticateClient($this->client, $admin);

        $this->client->request('POST', '/api/v1/admin/users/accounts', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'email' => $this->tag.'-made@synaplan.internal',
            'password' => 'Origin-list-1',
            'level' => 'NEW',
        ]));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $rows = $this->rowsByMail(['search' => $this->tag]);
        self::assertSame('admin', $rows[$this->tag.'-made@synaplan.internal']['origin']);
        self::assertSame((string) $admin->getId(), $rows[$this->tag.'-made@synaplan.internal']['originRef']);
        self::assertSame('setup', $rows[$this->tag.'-admin@synaplan.internal']['origin']);
        self::assertSame('wizard', $rows[$this->tag.'-admin@synaplan.internal']['originRef']);
    }

    public function testTheListKeepsToOneOriginAndAnUnknownValueListsEveryAccount(): void
    {
        $admin = $this->user('admin', 'ADMIN', AccountOrigin::Setup, 'bootstrap');
        $this->user('oidc', 'NEW', AccountOrigin::Oidc, 'https://idp.example/realms/school');
        $this->user('google', 'NEW', AccountOrigin::Signup, 'google');
        $this->user('old', 'NEW', AccountOrigin::Unknown, null);
        $this->authenticateClient($this->client, $admin);

        self::assertSame(['oidc'], $this->labels(['search' => $this->tag, 'origin' => 'oidc']));
        self::assertSame(['google'], $this->labels(['search' => $this->tag, 'origin' => 'signup']));
        self::assertSame(['old'], $this->labels(['search' => $this->tag, 'origin' => 'unknown']));
        self::assertSame([], $this->labels(['search' => $this->tag, 'origin' => 'partner']));
        self::assertSame(['admin', 'google', 'oidc', 'old'], $this->labels(['search' => $this->tag, 'origin' => 'not-an-origin']));

        $this->client->request('GET', '/api/v1/admin/users?'.http_build_query(['search' => $this->tag, 'origin' => 'oidc']));
        self::assertSame(1, $this->json()['total']);
        self::assertNull($this->rowsByMail(['search' => $this->tag])[$this->tag.'-old@synaplan.internal']['originRef']);
    }

    /**
     * @param array<string, string> $query
     *
     * @return list<string>
     */
    private function labels(array $query): array
    {
        $labels = array_map(
            fn (string $mail): string => substr($mail, strlen($this->tag) + 1, -strlen('@synaplan.internal')),
            array_keys($this->rowsByMail($query)),
        );
        sort($labels);

        return $labels;
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, array<string, mixed>>
     */
    private function rowsByMail(array $query): array
    {
        $this->client->request('GET', '/api/v1/admin/users?'.http_build_query($query));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $rows = [];
        foreach ($this->json()['users'] as $row) {
            self::assertArrayHasKey('origin', $row);
            self::assertArrayHasKey('originRef', $row);
            $rows[(string) $row['email']] = $row;
        }

        return $rows;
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

    private function user(string $label, string $level, AccountOrigin $origin, ?string $ref): User
    {
        $user = (new User())
            ->setMail($this->tag.'-'.$label.'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel($level)
            ->setOrigin($origin, $ref);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
