<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Iam;

use App\Entity\ExternalIdentity;
use App\Entity\OAuthToken;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Admin\AdminUserProvisioningService;
use App\Service\Iam\UserDeletionService;
use App\Service\PlatformLink\PlatformLifecycleService;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\AbstractHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An account is deleted while somebody else uses the installation. A second
 * connection plays them: their token changes after the deletion has begun
 * to read and right before it clears the token table, which it has to look
 * through because no index starts with the person. Both commit for real, so
 * these tests clean up after themselves.
 */
#[SkipDatabaseRollback]
final class UserDeletionRaceTest extends KernelTestCase
{
    private const SOMEBODY_ELSE = 987_654_377;
    private const CLIENT = 'user-deletion-race';
    private const CLEARS_THE_TOKENS = '/^DELETE .*BOAUTHTOKENS/';

    private EntityManagerInterface $em;
    private Connection $connection;
    private Connection $somebodyElse;
    private int $userId = 0;
    private int $identityId = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        $this->somebodyElse = DriverManager::getConnection($this->connection->getParams());
        $this->em->persist(new OAuthToken('race-'.bin2hex(random_bytes(8)), OAuthToken::KIND_ACCESS, self::CLIENT, self::SOMEBODY_ELSE, [], time() + 600));
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        while ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->somebodyElse->close();
        $this->connection->executeStatement('DELETE FROM BOAUTHTOKENS WHERE BCLIENTID = ?', [self::CLIENT]);
        $this->connection->executeStatement('DELETE FROM BEXTERNALIDENTITIES WHERE BUSERID = ?', [$this->userId]);
        $this->connection->executeStatement("DELETE FROM BAUDITLOG WHERE BRESOURCEKIND = 'platform_link' AND BRESOURCEID = ?", [(string) $this->identityId]);
        $this->connection->executeStatement('DELETE FROM BUSER WHERE BID = ?', [$this->userId]);
        parent::tearDown();
    }

    public function testAnAccountIsDeletedWhileSomebodyElseWrites(): void
    {
        $user = $this->person();
        $this->somebodyElseWritesMeanwhile();

        static::getContainer()->get(UserDeletionService::class)->deleteUser($user);

        $this->assertOnlyTheAccountIsGone();
    }

    /** The cloud that manages the account asks for it: the deletion is part of a larger transaction. */
    public function testAnAccountOfACloudIsDeletedWhileSomebodyElseWrites(): void
    {
        $user = $this->person();
        $identity = (new ExternalIdentity())
            ->setUserId($this->userId)
            ->setSource(self::CLIENT)
            ->setInstanceId('')
            ->setExternalId((string) $this->userId)
            ->setMode(ExternalIdentity::MODE_PROVISION)
            ->setStatus(ExternalIdentity::STATUS_ACTIVE);
        $this->em->persist($identity);
        $user->setUserDetails(['external_source' => self::CLIENT, 'external_id' => (string) $this->userId]);
        $this->em->flush();
        $this->identityId = (int) $identity->getId();
        $this->somebodyElseWritesMeanwhile();

        $answer = static::getContainer()->get(PlatformLifecycleService::class)->deleteCalledByApiKey($user, '127.0.0.1');

        self::assertTrue($answer['deleted'], $answer['message']);
        $this->assertOnlyTheAccountIsGone();
    }

    private function assertOnlyTheAccountIsGone(): void
    {
        self::assertFalse(static::getContainer()->get(UserRepository::class)->exists($this->userId));
        self::assertSame(
            [['BUSERID' => self::SOMEBODY_ELSE, 'BREVOKED' => 1]],
            $this->connection->fetchAllAssociative('SELECT BUSERID, BREVOKED FROM BOAUTHTOKENS WHERE BCLIENTID = ?', [self::CLIENT]),
        );
        self::assertSame(
            'REPEATABLE-READ',
            $this->connection->fetchOne('SELECT @@SESSION.transaction_isolation'),
            'the connection serves other requests afterwards',
        );
    }

    private function somebodyElseWritesMeanwhile(): void
    {
        $logger = static::getContainer()->get('monolog.logger.doctrine');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler(new class(function (): void {
            $this->somebodyElse->executeStatement('UPDATE BOAUTHTOKENS SET BREVOKED = 1 WHERE BCLIENTID = ?', [self::CLIENT]);
        }, self::CLEARS_THE_TOKENS) extends AbstractHandler {
            private bool $done = false;

            public function __construct(
                private readonly \Closure $before,
                private readonly string $statement,
            ) {
                parent::__construct(Level::Debug);
            }

            public function handle(LogRecord $record): bool
            {
                $sql = $record->context['sql'] ?? null;
                if (!$this->done && \is_string($sql) && 1 === preg_match($this->statement, $sql)) {
                    $this->done = true;
                    ($this->before)();
                }

                return false;
            }
        });
    }

    private function person(): User
    {
        $user = new User();
        $user->setMail('deletion-race-'.bin2hex(random_bytes(4)).'@example.com');
        $user->setProviderId(AdminUserProvisioningService::PROVIDER_ID);
        $user->setPw('');
        $user->setUserLevel('NEW');
        $user->setEmailVerified(true);
        $user->setCreated(date('YmdHis'));
        $this->em->persist($user);
        $this->em->flush();
        $this->userId = (int) $user->getId();

        return $user;
    }
}
