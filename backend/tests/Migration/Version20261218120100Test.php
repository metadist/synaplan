<?php

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Entity\Message;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261218120100;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The repair deactivates the active digests whose message is gone (left by
 * a digest job that outlived the chat delete) and touches nothing else. A
 * second run finds nothing to do.
 */
final class Version20261218120100Test extends KernelTestCase
{
    private const USER_ID = 987_654_402;

    private Connection $connection;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->em->getConnection();
        require_once \dirname(__DIR__, 2).'/migrations/Version20261218120100.php';
    }

    public function testOnlyActiveDigestsOfDeletedMessagesAreDeactivated(): void
    {
        $kept = $this->digest(8_950_000_000_001, $this->message());
        $orphan = $this->digest(8_950_000_000_002, 899_999_001);
        $alreadyInactive = $this->digest(8_950_000_000_003, 899_999_002, false);

        $this->repair();

        self::assertSame(
            [$kept => true, $orphan => false, $alreadyInactive => false],
            $this->activeStates([$kept, $orphan, $alreadyInactive]),
        );
        self::assertSame([], Version20261218120100::deactivations($this->connection), 'A second run finds nothing.');
    }

    private function repair(): void
    {
        foreach (Version20261218120100::deactivations($this->connection) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    private function message(): int
    {
        $message = (new Message())
            ->setUserId(self::USER_ID)
            ->setTrackingId(1_700_000_000)
            ->setUnixTimestamp(1_700_000_000)
            ->setDateTime('20231114221320')
            ->setMessageType('WEB')
            ->setText('Merke dir: Ich arbeite bei der Firma Acme.')
            ->setTopic('general')
            ->setDirection('IN')
            ->setStatus('complete');
        $this->em->persist($message);
        $this->em->flush();

        return (int) $message->getId();
    }

    private function digest(int $id, int $messageId, bool $active = true): int
    {
        $this->connection->executeStatement(
            "INSERT INTO BMESSAGEDIGESTS (BID, BUSERID, BCHATID, BMESSAGEID, BTITLE, BCHANNEL, BSOURCEDATE, BACTIVE, BCREATED)
             VALUES (?, ?, 4, ?, 'Arbeit bei Firma Acme', 'web', 1700000000, ?, 1700000000)",
            [$id, self::USER_ID, $messageId, $active ? 1 : 0],
        );

        return $id;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, bool>
     */
    private function activeStates(array $ids): array
    {
        $states = [];
        foreach ($ids as $id) {
            $states[$id] = 1 === (int) $this->connection->fetchOne('SELECT BACTIVE FROM BMESSAGEDIGESTS WHERE BID = ?', [$id]);
        }

        return $states;
    }
}
