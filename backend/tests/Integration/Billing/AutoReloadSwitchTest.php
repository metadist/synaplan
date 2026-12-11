<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Service\Billing\BillingSetting;
use App\Service\Billing\Reload\ReloadLimits;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Money rule M10 on the real settings table: when the stored switch for
 * automatic reloads goes off, the next request reads "off".
 *
 * A request, and a worker between two messages, starts with an empty entity
 * manager; the test stands for that with `clear()`. Inside one request the
 * entity manager may still hand out the row it read first, which is why the
 * code that charges reads the switch once per message, at charge time.
 */
final class AutoReloadSwitchTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $em;
    private ReloadLimits $limits;

    /** The stored value before the test, or null when there was no row. */
    private ?string $before = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->limits = static::getContainer()->get(ReloadLimits::class);

        $before = $this->connection->fetchOne('SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, BillingSetting::AUTO_RELOAD->value]);
        $this->before = false === $before ? null : (string) $before;
    }

    protected function tearDown(): void
    {
        $this->store($this->before);
        parent::tearDown();
    }

    public function testSwitchedOffInTheDatabaseItIsOffFromTheNextRequest(): void
    {
        $this->store('true');
        $this->em->clear();
        self::assertTrue($this->limits->autoReloadOn());

        // An administrator, or another node, switches it off.
        $this->store('false');
        $this->em->clear();

        self::assertFalse($this->limits->autoReloadOn(), 'the next request reads the row as it is now');
    }

    public function testWithoutAStoredRowItIsOffFromTheNextRequest(): void
    {
        $this->store('true');
        $this->em->clear();
        self::assertTrue($this->limits->autoReloadOn());

        $this->store(null);
        $this->em->clear();

        self::assertFalse($this->limits->autoReloadOn(), 'the default in code is off');
    }

    /** Writes the stored switch past the entity manager, the way another process does. Null removes the row. */
    private function store(?string $value): void
    {
        $this->connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, BillingSetting::AUTO_RELOAD->value]);
        if (null !== $value) {
            $this->connection->executeStatement(
                'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)',
                [BillingSetting::GROUP, BillingSetting::AUTO_RELOAD->value, $value],
            );
        }
    }
}
