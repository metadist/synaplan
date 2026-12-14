<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\User;
use App\Exception\ApiKeyPlanRequiredException;
use App\Model\AccountLevel;
use App\Service\Billing\BillingService;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Billing\StripePriceMap;
use App\Tests\Trait\AuthenticatedTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * An API key is part of every seat. The seat rule limits the models a key
 * reaches, not who can have one: EDU, CORE and PRO create a key while the
 * rule is on, through the real route. Without billing every level can, as
 * before the seats.
 *
 * The rule is stored as on for the length of a test and set back
 * afterwards.
 */
final class ApiKeySeatTest extends WebTestCase
{
    use AuthenticatedTestTrait;

    private KernelBrowser $client;

    /** The stored switch before the test, or null when there was no row. */
    private ?string $switchBefore = null;

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();

        $before = $this->connection()->fetchOne('SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, BillingSetting::SEAT_MODEL_RULES->value]);
        $this->switchBefore = false === $before ? null : (string) $before;
        $this->storeSwitch('true');
    }

    protected function tearDown(): void
    {
        $this->storeSwitch($this->switchBefore);
        foreach ($this->userIds as $userId) {
            $this->connection()->executeStatement('DELETE FROM BAPIKEYS WHERE BOWNERID = ?', [$userId]);
            $this->connection()->executeStatement('DELETE FROM BUSER WHERE BID = ?', [$userId]);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function seats(): iterable
    {
        foreach (AccountLevel::SEATS as $seat) {
            yield $seat => [$seat];
        }
    }

    #[DataProvider('seats')]
    public function testASeatCanCreateAKeyWhileTheModelRuleIsOn(string $seat): void
    {
        $user = $this->account($seat);
        $this->authenticateClient($this->client, $user);

        $this->client->request('POST', '/api/v1/apikeys', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['name' => 'Bot']));

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);
        $key = (string) ($body['api_key']['key'] ?? '');
        self::assertStringStartsWith('sk_', $key);

        // The new key is one the public API takes.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/v1/models', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$key]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    public function testAnAccountWithoutAPlanStillCannotWhileBillingIsOn(): void
    {
        $user = $this->account(AccountLevel::FREE);
        $this->authenticateClient($this->client, $user);

        $this->client->request('POST', '/api/v1/apikeys', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['name' => 'Bot']));

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);
        self::assertSame(ApiKeyPlanRequiredException::CODE, $body['code']);
    }

    /** @return iterable<string, array{string}> */
    public static function everyLevel(): iterable
    {
        foreach (AccountLevel::CODES as $level) {
            yield $level => [$level];
        }
    }

    #[DataProvider('everyLevel')]
    public function testWithoutBillingEveryLevelCanCreateAKey(string $level): void
    {
        // An installation without a Stripe key and without a price: the gate every key route asks.
        $gate = new PremiumFeatureGate(new BillingService('', new StripePriceMap([])));
        $user = (new User())->setUserLevel($level);
        $user->setEmailVerified(true);

        $gate->assertApiKeysAllowed($user);

        self::assertTrue($gate->isUnlockedFor($user));
    }

    private function account(string $level): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setMail('key-seat-'.bin2hex(random_bytes(4)).'@synaplan.internal')
            ->setType('WEB')
            ->setProviderId('key-seat-'.bin2hex(random_bytes(6)))
            ->setUserLevel($level);
        $user->setCreated(date('YmdHis'));
        $user->setEmailVerified(true);
        $em->persist($user);
        $em->flush();
        $this->userIds[] = (int) $user->getId();

        return $user;
    }

    /** Writes the stored switch past the entity manager. Null removes the row. */
    private function storeSwitch(?string $value): void
    {
        $this->connection()->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, BillingSetting::SEAT_MODEL_RULES->value]);
        if (null !== $value) {
            $this->connection()->executeStatement(
                'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)',
                [BillingSetting::GROUP, BillingSetting::SEAT_MODEL_RULES->value, $value],
            );
        }
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
