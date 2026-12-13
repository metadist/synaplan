<?php

declare(strict_types=1);

namespace App\Tests\Integration\Billing;

use App\Entity\Config;
use App\Model\ModelClass;
use App\Repository\ConfigRepository;
use App\Service\Billing\BillingSetting;
use App\Service\Billing\Reload\ReloadLimits;
use App\Service\Billing\SeatModelRules;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * A stored billing setting is read as it is in the database now, also in
 * a process that never clears its entity manager.
 *
 * A mail watcher or a worker runs for hours and keeps the entities it
 * loaded. An entity loaded once keeps the value it was loaded with: a
 * second lookup of the same row hands out the same object, unchanged,
 * whatever another process stored in between. So the reader of the
 * billing settings asks for the stored text and not for the entity.
 *
 * Each test loads the row as an entity first, changes it with one SQL
 * update, the way another process does, and clears nothing. The seat
 * settings are kept for a few seconds ({@see SeatModelRules::KEEP_SECONDS}),
 * so that test moves the clock past the keep. The switch for automatic
 * reloads is kept nowhere and reads the new value at once.
 */
final class StoredSettingReadTest extends KernelTestCase
{
    private const SETTINGS = [BillingSetting::SEAT_MODEL_CLASSES, BillingSetting::AUTO_RELOAD];

    private Connection $connection;

    /** @var array<string, string|null> the stored text of each setting before the test, null when there was no row */
    private array $before = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);
        foreach (self::SETTINGS as $setting) {
            $before = $this->connection->fetchOne('SELECT BVALUE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, $setting->value]);
            $this->before[$setting->value] = false === $before ? null : (string) $before;
        }
    }

    protected function tearDown(): void
    {
        foreach (self::SETTINGS as $setting) {
            $this->store($setting, $this->before[$setting->value]);
        }
        static::getContainer()->get(SeatModelRules::class)->reset();
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testASeatSettingAnotherProcessStoredHoldsOnceTheKeepIsOver(): void
    {
        $clock = new MockClock('2030-01-01 12:00:00');
        Clock::set($clock);
        $rules = static::getContainer()->get(SeatModelRules::class);
        $rules->reset();
        $this->store(BillingSetting::SEAT_MODEL_CLASSES, '{"EDU":["basic"]}');
        $row = $this->loadedAsAnEntity(BillingSetting::SEAT_MODEL_CLASSES);

        self::assertSame([ModelClass::Basic], $rules->classesOf('EDU'));

        $this->anotherProcessStores(BillingSetting::SEAT_MODEL_CLASSES, '{"EDU":["basic","regular"]}');

        self::assertSame([ModelClass::Basic], $rules->classesOf('EDU'), 'the value read is kept for a few seconds');
        $clock->sleep(SeatModelRules::KEEP_SECONDS);
        self::assertSame([ModelClass::Basic, ModelClass::Regular], $rules->classesOf('EDU'), 'after the keep the row is read as it is stored now');
        self::assertSame('{"EDU":["basic"]}', $row->getValue(), 'the entity this process loaded still holds the old value: nothing was cleared');
    }

    public function testTheReloadSwitchAnotherProcessStoredHoldsAtTheNextQuestion(): void
    {
        $limits = static::getContainer()->get(ReloadLimits::class);
        $this->store(BillingSetting::AUTO_RELOAD, 'true');
        $row = $this->loadedAsAnEntity(BillingSetting::AUTO_RELOAD);

        self::assertTrue($limits->autoReloadOn());

        $this->anotherProcessStores(BillingSetting::AUTO_RELOAD, 'false');

        self::assertFalse($limits->autoReloadOn(), 'the switch is kept nowhere, so off holds at once');
        self::assertSame('true', $row->getValue(), 'the entity this process loaded still holds the old value: nothing was cleared');
    }

    /** The row as the entity manager of this process holds it from now on. */
    private function loadedAsAnEntity(BillingSetting $setting): Config
    {
        $row = static::getContainer()->get(ConfigRepository::class)->findByOwnerGroupAndSetting(0, BillingSetting::GROUP, $setting->value);
        self::assertInstanceOf(Config::class, $row);

        return $row;
    }

    /** One SQL update of the row, past the entity manager. The row keeps its id, so the entity above is the same row. */
    private function anotherProcessStores(BillingSetting $setting, string $value): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE BCONFIG SET BVALUE = ? WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?',
            [$value, BillingSetting::GROUP, $setting->value],
        );
        self::assertSame(1, $changed);
    }

    /** Puts a stored setting in place before a test and back after it. Null removes the row. */
    private function store(BillingSetting $setting, ?string $value): void
    {
        $this->connection->executeStatement('DELETE FROM BCONFIG WHERE BOWNERID = 0 AND BGROUP = ? AND BSETTING = ?', [BillingSetting::GROUP, $setting->value]);
        if (null !== $value) {
            $this->connection->executeStatement(
                'INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE) VALUES (0, ?, ?, ?)',
                [BillingSetting::GROUP, $setting->value, $value],
            );
        }
    }
}
