<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportTurn;
use App\Service\Project\ProjectException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/** One export at a time per person, for as long as the request lives. */
final class ProjectExportTurnTest extends TestCase
{
    private const PERSON = 7;

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/project-export-turn-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        self::assertSame([], glob($this->folder.'/*'), 'a turn that was given back leaves no file');
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
    }

    public function testASecondExportWaitsAndTheTurnComesBack(): void
    {
        $turn = $this->turn();
        $running = $turn->take(self::PERSON);

        self::assertTrue($turn->isTaken(self::PERSON));
        self::assertTrue($this->isRefused($turn));
        self::assertFalse($turn->isTaken(self::PERSON + 1), 'another person does not wait');

        $running->release();

        self::assertFalse($turn->isTaken(self::PERSON));
        $turn->take(self::PERSON)->release();
    }

    /**
     * A reader who takes one piece slower than the shared lock lives: PHP
     * waits in the write and renews nothing, so the shared turn runs out
     * while the worker is still held.
     */
    public function testTheTurnHoldsOnThisServerAfterTheSharedOneRanOut(): void
    {
        $running = $this->turn()->take(self::PERSON);
        $afterItRanOut = $this->turn();

        self::assertTrue($afterItRanOut->isTaken(self::PERSON));
        self::assertTrue($this->isRefused($afterItRanOut));
        self::assertFalse($afterItRanOut->isTaken(self::PERSON + 1), 'another person does not wait');

        $running->release();

        self::assertFalse($afterItRanOut->isTaken(self::PERSON));
    }

    public function testARefusalOnThisServerLeavesTheSharedTurnFree(): void
    {
        $shared = new LockFactory(new InMemoryStore());
        $running = $this->turn()->take(self::PERSON);
        $turn = $this->turn($shared);

        self::assertTrue($this->isRefused($turn));

        self::assertTrue($shared->createLock('project-export-'.self::PERSON)->acquire(), 'the refused export took nothing along');
        $running->release();
    }

    public function testAStoreThatWentAwayStopsNothingAndTheServerGivesTheTurnBack(): void
    {
        $store = new class extends InMemoryStore {
            public bool $away = false;

            public function putOffExpiration(Key $key, float $ttl): void
            {
                if ($this->away) {
                    throw new LockConflictedException();
                }
                parent::putOffExpiration($key, $ttl);
            }

            public function delete(Key $key): void
            {
                if ($this->away) {
                    throw new LockReleasingException('The store is away');
                }
                parent::delete($key);
            }

            public function exists(Key $key): bool
            {
                return !$this->away && parent::exists($key);
            }
        };
        $running = $this->turn(new LockFactory($store))->take(self::PERSON);
        $store->away = true;

        $running->keep();
        $running->release();

        self::assertFalse($this->turn()->isTaken(self::PERSON));
    }

    public function testAFolderThatCannotBeWrittenRefusesNoExport(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');
        $turn = new ProjectExportTurn(new LockFactory(new InMemoryStore()), $logger, __FILE__.'/no-folder');

        $running = $turn->take(self::PERSON);

        self::assertTrue($turn->isTaken(self::PERSON), 'the shared turn still counts');
        $running->release();
        self::assertFalse($turn->isTaken(self::PERSON));
    }

    private function turn(?LockFactory $shared = null): ProjectExportTurn
    {
        return new ProjectExportTurn($shared ?? new LockFactory(new InMemoryStore()), new NullLogger(), $this->folder);
    }

    private function isRefused(ProjectExportTurn $turn): bool
    {
        try {
            $turn->take(self::PERSON)->release();
        } catch (ProjectException $e) {
            self::assertSame(ProjectException::EXPORT_RUNNING, $e->reason);

            return true;
        }

        return false;
    }
}
