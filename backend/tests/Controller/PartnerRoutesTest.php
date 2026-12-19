<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Partner;
use App\Entity\PartnerCustomer;
use App\Entity\User;
use App\Model\AccountActivityChannel;
use App\Repository\ConfigRepository;
use App\Repository\PartnerRepository;
use App\Repository\UserRepository;
use App\Service\Iam\IamConfig;
use App\Service\Iam\Partner\PartnerCustomers;
use App\Service\Iam\Partner\PartnerRefusal;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The three audiences of the partner registry over HTTP: an administrator
 * changes it, a distributor reads numbers of its own partners, and a
 * partner's manager reads its own partner's customers. Everyone else gets
 * 404, and so does everyone while the switch is off.
 */
final class PartnerRoutesTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testWhileTheSwitchIsOffNobodyReachesARoute(): void
    {
        $this->switch(false);
        $partner = $this->partner('off');
        $distributor = $this->account('off-distributor');
        $partner->setDistributorId((int) $distributor->getId());
        $manager = $this->account('off-manager');
        $this->link($manager, $partner, PartnerCustomer::ROLE_MANAGER);
        $this->em->flush();

        self::assertSame(Response::HTTP_NOT_FOUND, $this->get($this->account('off-admin', true), '/api/v1/admin/partners'));
        self::assertSame(Response::HTTP_NOT_FOUND, $this->get($distributor, '/api/v1/distributor/overview'));
        self::assertSame(Response::HTTP_NOT_FOUND, $this->get($manager, '/api/v1/partner/users'));
        $this->client->request('GET', '/api/v1/config/runtime');
        self::assertFalse($this->json()['features']['iamPartners']);
        self::assertSame(['distributor' => false, 'manager' => null], $this->json()['partnerRole']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routesOfARole(): iterable
    {
        yield 'the administrator list' => ['GET', '/api/v1/admin/partners'];
        yield 'the distributor numbers' => ['GET', '/api/v1/distributor/overview'];
        yield 'the manager list' => ['GET', '/api/v1/partner/users'];
    }

    #[DataProvider('routesOfARole')]
    public function testARouteAsksForASignIn(string $method, string $uri): void
    {
        $this->switch(true);

        $this->client->request($method, $uri);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->code());
    }

    public function testAnAccountWithoutARoleFindsNoPartnerPage(): void
    {
        $this->switch(true);
        $partner = $this->partner('plain');
        $customer = $this->account('plain-customer');
        $this->link($customer, $partner);
        $this->authenticateClient($this->client, $customer);

        $this->client->request('GET', '/api/v1/admin/partners');
        self::assertSame(Response::HTTP_FORBIDDEN, $this->code());
        $this->client->request('GET', '/api/v1/distributor/overview');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->code());
        $this->client->request('GET', '/api/v1/partner/users');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->code(), 'A customer is no manager: it does not read the list it is on.');
        $this->client->request('GET', '/api/v1/config/runtime');
        self::assertTrue($this->json()['features']['iamPartners']);
        self::assertSame(['distributor' => false, 'manager' => null], $this->json()['partnerRole']);
    }

    public function testAnAdministratorAddsChangesAndRemovesAPartner(): void
    {
        $this->switch(true);
        $admin = $this->account('crud-admin', true);
        $distributor = $this->account('crud-distributor');
        $this->authenticateClient($this->client, $admin);
        $slug = $this->slug('crud');

        $this->send('POST', '/api/v1/admin/partners', ['slug' => $slug, 'name' => 'Crud Schools', 'distributorEmail' => $distributor->getMail()]);
        self::assertSame(Response::HTTP_CREATED, $this->code());
        $partner = $this->json()['partner'];
        self::assertSame($slug, $partner['slug']);
        self::assertSame('Crud Schools', $partner['name']);
        self::assertSame(Partner::STATUS_ACTIVE, $partner['status']);
        self::assertFalse($partner['locked']);
        self::assertNull($partner['signIn']);
        self::assertSame(['id' => $distributor->getId(), 'email' => $distributor->getMail(), 'signsInThrough' => null], $partner['distributor']);
        self::assertSame(0, $partner['customers']);
        self::assertStringContainsString('"doors":{}', (string) $this->client->getResponse()->getContent(), 'A partner without customers answers an empty map, not a list.');
        $uri = '/api/v1/admin/partners/'.$partner['id'];

        $this->send('POST', '/api/v1/admin/partners', ['slug' => $slug, 'name' => 'Again']);
        $this->assertRefused(Response::HTTP_CONFLICT, PartnerRefusal::Taken);
        $this->send('POST', '/api/v1/admin/partners', ['slug' => 'Not A Slug', 'name' => 'Bad']);
        $this->assertRefused(Response::HTTP_BAD_REQUEST, PartnerRefusal::Invalid);

        $this->send('PATCH', $uri, ['name' => 'Crud Academy', 'status' => Partner::STATUS_PAUSED, 'distributorEmail' => null]);
        self::assertSame(Response::HTTP_OK, $this->code());
        self::assertSame('Crud Academy', $this->json()['partner']['name']);
        self::assertSame(Partner::STATUS_PAUSED, $this->json()['partner']['status']);
        self::assertNull($this->json()['partner']['distributor']);
        $this->send('PATCH', $uri, ['status' => 'closed']);
        $this->assertRefused(Response::HTTP_BAD_REQUEST, PartnerRefusal::Invalid);
        $this->send('PATCH', $uri, ['distributorEmail' => 'nobody-'.uniqid().'@synaplan.internal']);
        $this->assertRefused(Response::HTTP_NOT_FOUND, PartnerRefusal::AccountNotFound);

        $this->client->request('GET', '/api/v1/admin/partners');
        self::assertSame(Response::HTTP_OK, $this->code());
        self::assertContains($slug, array_column($this->json()['partners'], 'slug'));
        self::assertStringNotContainsString('"doors":[]', (string) $this->client->getResponse()->getContent());
        self::assertSame(IamConfig::DEFAULT_PARTNERS_ACTIVE_DAYS, $this->json()['activeDays']);

        $this->client->request('DELETE', $uri);
        self::assertSame(Response::HTTP_NO_CONTENT, $this->code());
        $this->client->request('DELETE', $uri);
        $this->assertRefused(Response::HTTP_NOT_FOUND, PartnerRefusal::NotFound);
        $this->client->request('GET', $uri.'/users');
        $this->assertRefused(Response::HTTP_NOT_FOUND, PartnerRefusal::NotFound);
    }

    public function testAnAdministratorNamesCustomersAndManagers(): void
    {
        $this->switch(true);
        $this->authenticateClient($this->client, $this->account('people-admin', true));
        $partner = $this->partner('people');
        $paused = $this->partner('people-paused');
        $paused->setStatus(Partner::STATUS_PAUSED);
        $this->em->flush();
        $ada = $this->account('people-ada');
        $uri = '/api/v1/admin/partners/'.$partner->getId().'/users';

        $this->send('PUT', $uri, ['email' => strtoupper((string) $ada->getMail()), 'role' => PartnerCustomer::ROLE_MANAGER]);
        self::assertSame(Response::HTTP_OK, $this->code());
        self::assertSame([
            'id' => $ada->getId(),
            'email' => $ada->getMail(),
            'via' => PartnerCustomer::VIA_ADMIN,
            'role' => PartnerCustomer::ROLE_MANAGER,
            'roleVia' => PartnerCustomer::ROLE_VIA_ADMIN,
        ], $this->json()['user']);

        $this->send('PUT', $uri, ['email' => $ada->getMail(), 'role' => 'owner']);
        $this->assertRefused(Response::HTTP_BAD_REQUEST, PartnerRefusal::Invalid);
        $this->send('PUT', $uri, ['email' => 'nobody-'.uniqid().'@synaplan.internal', 'role' => PartnerCustomer::ROLE_CUSTOMER]);
        $this->assertRefused(Response::HTTP_NOT_FOUND, PartnerRefusal::AccountNotFound);
        $this->send('PUT', '/api/v1/admin/partners/'.$paused->getId().'/users', ['email' => $this->account('people-late')->getMail(), 'role' => PartnerCustomer::ROLE_CUSTOMER]);
        $this->assertRefused(Response::HTTP_CONFLICT, PartnerRefusal::Paused);

        $this->client->request('GET', $uri);
        self::assertSame(Response::HTTP_OK, $this->code());
        $page = $this->json();
        self::assertSame(1, $page['total']);
        self::assertSame($ada->getId(), $page['users'][0]['id']);
        self::assertSame(PartnerCustomer::ROLE_VIA_ADMIN, $page['users'][0]['roleVia']);

        $this->client->request('DELETE', '/api/v1/admin/partners/'.$partner->getId());
        $this->assertRefused(Response::HTTP_CONFLICT, PartnerRefusal::InUse);

        $this->client->request('DELETE', '/api/v1/admin/partners/'.$paused->getId().'/users/'.$ada->getId());
        $this->assertRefused(Response::HTTP_NOT_FOUND, PartnerRefusal::AccountNotFound);
        $this->client->request('DELETE', $uri.'/'.$ada->getId());
        self::assertSame(Response::HTTP_NO_CONTENT, $this->code());
        $this->client->request('GET', $uri);
        self::assertSame(0, $this->json()['total']);
    }

    public function testADistributorReadsTheNumbersOfItsOwnPartnersOnly(): void
    {
        $this->switch(true);
        $distributor = $this->account('numbers-distributor');
        $rival = $this->account('numbers-rival');
        $first = $this->partner('numbers-first', $distributor);
        $second = $this->partner('numbers-second', $distributor);
        $foreign = $this->partner('numbers-foreign', $rival);
        $active = $this->account('numbers-active');
        static::getContainer()->get(UserRepository::class)->touchLastActive($active, AccountActivityChannel::Web, time());
        $this->link($active, $first);
        $this->link($this->account('numbers-quiet'), $first);
        $this->link($this->account('numbers-other'), $foreign);
        $this->em->flush();

        $this->authenticateClient($this->client, $distributor);
        $this->client->request('GET', '/api/v1/distributor/overview?partner='.$foreign->getSlug().'&id='.$foreign->getId());

        self::assertSame(Response::HTTP_OK, $this->code());
        $body = $this->json();
        self::assertSame([
            ['slug' => $first->getSlug(), 'name' => $first->getName(), 'status' => Partner::STATUS_ACTIVE, 'customers' => 2, 'activeCustomers' => 1],
            ['slug' => $second->getSlug(), 'name' => $second->getName(), 'status' => Partner::STATUS_ACTIVE, 'customers' => 0, 'activeCustomers' => 0],
        ], $body['partners']);
        self::assertSame(['partners' => 2, 'customers' => 2, 'activeCustomers' => 1], $body['totals']);
        self::assertSame(IamConfig::DEFAULT_PARTNERS_ACTIVE_DAYS, $body['activeDays']);
        $raw = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('@', $raw, 'A distributor reads numbers: no address is in the answer.');
        self::assertStringNotContainsString($foreign->getSlug(), $raw);

        $this->client->request('GET', '/api/v1/partner/users');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->code(), 'A distributor is no manager: it reads no customer list.');
        $this->client->request('GET', '/api/v1/admin/partners');
        self::assertSame(Response::HTTP_FORBIDDEN, $this->code());
        $this->client->request('GET', '/api/v1/config/runtime');
        self::assertSame(['distributor' => true, 'manager' => null], $this->json()['partnerRole']);
    }

    public function testAManagerReadsTheCustomersOfItsOwnPartnerOnly(): void
    {
        $this->switch(true);
        $own = $this->partner('manager-own');
        $foreign = $this->partner('manager-foreign');
        $manager = $this->account('manager-lead');
        $this->link($manager, $own, PartnerCustomer::ROLE_MANAGER);
        $customer = $this->account('manager-customer');
        $customer->setUserDetails(['firstName' => 'Ada', 'lastName' => 'Lovelace']);
        $this->link($customer, $own);
        $stranger = $this->account('manager-stranger');
        $this->link($stranger, $foreign);
        $this->em->flush();

        $this->authenticateClient($this->client, $manager);
        $this->client->request('GET', '/api/v1/partner/users?partner='.$foreign->getSlug().'&id='.$foreign->getId().'&partnerId='.$foreign->getId());

        self::assertSame(Response::HTTP_OK, $this->code());
        $body = $this->json();
        self::assertSame(['slug' => $own->getSlug(), 'name' => $own->getName(), 'status' => Partner::STATUS_ACTIVE], $body['partner']);
        self::assertSame(2, $body['total']);
        self::assertSame(1, $body['page']);
        self::assertEqualsCanonicalizing([$manager->getMail(), $customer->getMail()], array_column($body['users'], 'email'));
        foreach ($body['users'] as $row) {
            self::assertSame(['email', 'name', 'status', 'via', 'role', 'joined', 'lastActive'], array_keys($row), 'A manager gets no account id and not who gave a role.');
        }
        self::assertStringNotContainsString((string) $stranger->getMail(), (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/api/v1/partner/users?page=2&perPage=1');
        self::assertCount(1, $this->json()['users']);
        self::assertSame(2, $this->json()['page']);
        self::assertSame(1, $this->json()['perPage']);

        $this->client->request('GET', '/api/v1/admin/partners/'.$foreign->getId().'/users');
        self::assertSame(Response::HTTP_FORBIDDEN, $this->code(), 'A manager is no administrator.');
        $this->client->request('GET', '/api/v1/distributor/overview');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->code());
        $this->client->request('GET', '/api/v1/config/runtime');
        self::assertSame(['distributor' => false, 'manager' => ['slug' => $own->getSlug(), 'name' => $own->getName()]], $this->json()['partnerRole']);
    }

    public function testAManagerLosesTheListWithTheRole(): void
    {
        $this->switch(true);
        $partner = $this->partner('demoted');
        $manager = $this->account('demoted-manager');
        $this->link($manager, $partner, PartnerCustomer::ROLE_MANAGER);
        $this->authenticateClient($this->client, $manager);
        $this->client->request('GET', '/api/v1/partner/users');
        self::assertSame(Response::HTTP_OK, $this->code());

        static::getContainer()->get(PartnerCustomers::class)->setManager((int) $manager->getId(), $partner, false, PartnerCustomer::ROLE_VIA_ADMIN);

        $this->client->request('GET', '/api/v1/partner/users');
        self::assertSame(Response::HTTP_NOT_FOUND, $this->code());
    }

    private function switch(bool $on): void
    {
        static::getContainer()->get(ConfigRepository::class)
            ->setValue(0, IamConfig::CONFIG_GROUP, IamConfig::KEY_PARTNERS_ENABLED, $on ? '1' : '0');
        $this->em->flush();
    }

    private function partner(string $name, ?User $distributor = null): Partner
    {
        $partner = static::getContainer()->get(PartnerRepository::class)->findOrCreate($this->slug($name), ucfirst($name));
        $partner->setDistributorId(null === $distributor ? null : (int) $distributor->getId());
        $this->em->flush();

        return $partner;
    }

    private function link(User $user, Partner $partner, string $role = PartnerCustomer::ROLE_CUSTOMER): void
    {
        $customers = static::getContainer()->get(PartnerCustomers::class);
        $customers->assign($user, $partner, 0);
        if (PartnerCustomer::ROLE_MANAGER === $role) {
            $customers->setManager((int) $user->getId(), $partner, true, PartnerCustomer::ROLE_VIA_ADMIN);
        }
    }

    private function account(string $name, bool $admin = false): User
    {
        $user = (new User())
            ->setMail($name.'-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('local')
            ->setUserLevel($admin ? 'ADMIN' : 'NEW');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $user->setUserDetails([]);
        $user->setPaymentDetails([]);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function slug(string $name): string
    {
        return substr('t-'.$name.'-'.bin2hex(random_bytes(4)), 0, 32);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(string $method, string $uri, array $payload): void
    {
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function assertRefused(int $status, PartnerRefusal $reason): void
    {
        self::assertSame($status, $this->code(), (string) $this->client->getResponse()->getContent());
        self::assertSame($reason->value, $this->json()['code']);
        self::assertNotSame('', $this->json()['error']);
    }

    /** The status of a GET as this account. */
    private function get(User $user, string $uri): int
    {
        $this->authenticateClient($this->client, $user);
        $this->client->request('GET', $uri);

        return $this->code();
    }

    private function code(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
