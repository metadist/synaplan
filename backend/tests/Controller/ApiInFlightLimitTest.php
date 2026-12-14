<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\ApiKey;
use App\Entity\User;
use App\EventSubscriber\ApiInFlightLimit;
use App\Service\Api\ApiInFlightSlots;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * The in-flight cap through the real kernel: an account whose slots are all
 * taken gets 429 before its request reaches a provider, and gets through
 * again once a slot is free.
 */
final class ApiInFlightLimitTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $key;
    private int $userId;

    /** @var list<LockInterface> */
    private array $held = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $em = static::getContainer()->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);

        $user = (new User())
            ->setMail('in-flight-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('in-flight-'.uniqid())
            ->setUserLevel('BUSINESS');
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();
        $this->userId = (int) $user->getId();

        $this->key = 'sk_'.bin2hex(random_bytes(20));
        $em->persist((new ApiKey())
            ->setOwner($user)
            ->setKey($this->key)
            ->setStatus('active')
            ->setName('In-flight test key')
            ->setScopes(['api']));
        $em->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->held as $slot) {
            $slot->release();
        }
        parent::tearDown();
    }

    public function testEveryCappedRouteExists(): void
    {
        $routes = static::getContainer()->get(RouterInterface::class)->getRouteCollection();

        foreach (ApiInFlightLimit::ROUTES as $name) {
            self::assertNotNull($routes->get($name), sprintf('The in-flight cap names the route "%s", which does not exist.', $name));
        }
    }

    public function testWithEverySlotTakenTheNextRequestIsRefusedAndAFreedSlotLetsItThrough(): void
    {
        $slots = static::getContainer()->get(ApiInFlightSlots::class);
        for ($i = 0; $i < ApiInFlightSlots::MAX_CONCURRENT; ++$i) {
            $slot = $slots->acquire($this->userId);
            self::assertInstanceOf(LockInterface::class, $slot);
            $this->held[] = $slot;
        }

        $this->embed();
        self::assertSame(429, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame('1', $this->client->getResponse()->headers->get('Retry-After'));
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('too_many_concurrent_requests', $body['error']['code'] ?? null);

        array_pop($this->held)->release();
        $this->embed();
        self::assertNotSame(429, $this->client->getResponse()->getStatusCode(), 'A freed slot must let the next request through.');

        $this->embed();
        self::assertNotSame(429, $this->client->getResponse()->getStatusCode(), 'A finished request must give its slot back.');
    }

    private function embed(): void
    {
        $this->client->request('POST', '/v1/embeddings', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->key,
            'CONTENT_TYPE' => 'application/json',
        ], content: (string) json_encode(['model' => 'not-a-model', 'input' => 'hi']));
    }
}
