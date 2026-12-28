<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportPlaces;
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
    /** FRANKENPHP_STREAM_WORKER_NUM of a server with one place for exports, and with two. */
    private const ONE_PLACE = '4';
    private const TWO_PLACES = '8';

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
        $turn = new ProjectExportTurn(new LockFactory(new InMemoryStore()), $logger, $this->places(), __FILE__.'/no-folder');

        $running = $turn->take(self::PERSON);

        self::assertTrue($turn->isTaken(self::PERSON), 'the shared turn still counts');
        $running->release();
        self::assertFalse($turn->isTaken(self::PERSON));
    }

    public function testAServerThatSendsAsManyExportsAsItMayRefusesTheNextPersonAndKeepsNothingOfTheirs(): void
    {
        $shared = new LockFactory(new InMemoryStore());
        $turn = $this->turn($shared, self::ONE_PLACE);
        $running = $turn->take(self::PERSON);

        try {
            $turn->take(self::PERSON + 1);
            self::fail('the only place is taken');
        } catch (ProjectException $e) {
            self::assertSame([ProjectException::EXPORT_BUSY, 503], [$e->reason, $e->getCode()]);
        }
        self::assertFalse($turn->isTaken(self::PERSON + 1), 'no export of theirs runs');
        self::assertTrue($shared->createLock('project-export-'.(self::PERSON + 1))->acquire(), 'the refused export took nothing along');

        $running->release();

        $turn->take(self::PERSON + 2)->release();
    }

    public function testOnePersonNeverTakesTwoPlaces(): void
    {
        $turn = $this->turn(null, self::TWO_PLACES);
        $running = $turn->take(self::PERSON);

        self::assertTrue($this->isRefused($turn), 'their own export runs; the server is not full');
        $next = $turn->take(self::PERSON + 1);
        self::assertTrue($this->places(self::TWO_PLACES)->areTaken());

        $running->release();
        $next->release();
    }

    public function testAskingWhetherAnExportRunsTakesNoPlace(): void
    {
        $turn = $this->turn(null, self::ONE_PLACE);
        $running = $turn->take(self::PERSON);

        self::assertFalse($turn->isTaken(self::PERSON + 1), 'the full server is not their export');
        self::assertTrue($turn->isTaken(self::PERSON));

        $running->release();

        self::assertFalse($turn->isTaken(self::PERSON));
        self::assertFalse($this->places(self::ONE_PLACE)->areTaken());
    }

    public function testAServerThatCannotCountItsPlacesRefusesNoExport(): void
    {
        $places = new ProjectExportPlaces(new NullLogger(), __FILE__.'/no-folder', self::ONE_PLACE);
        $turn = new ProjectExportTurn(new LockFactory(new InMemoryStore()), new NullLogger(), $places, $this->folder);

        $running = $turn->take(self::PERSON);
        $next = $turn->take(self::PERSON + 1);

        $running->release();
        $next->release();
    }

    private function turn(?LockFactory $shared = null, ?string $streamWorkers = null): ProjectExportTurn
    {
        return new ProjectExportTurn($shared ?? new LockFactory(new InMemoryStore()), new NullLogger(), $this->places($streamWorkers), $this->folder);
    }

    private function places(?string $streamWorkers = null): ProjectExportPlaces
    {
        return new ProjectExportPlaces(new NullLogger(), $this->folder, $streamWorkers);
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
