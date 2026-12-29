<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project\Export;

use App\Service\Project\Export\ProjectExportPlaces;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** All exports of one server together take at most a quarter of its workers for long answers. */
final class ProjectExportPlacesTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/project-export-places-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        self::assertSame([], glob($this->folder.'/*'), 'a place that was given back leaves no file');
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
    }

    #[DataProvider('pools')]
    public function testAQuarterOfThePoolAndAtLeastOne(?string $streamWorkers, int $places): void
    {
        self::assertSame($places, $this->places($streamWorkers)->count());
    }

    /** @return iterable<string, array{?string, int}> */
    public static function pools(): iterable
    {
        yield 'not set: the pool has 16' => [null, 4];
        yield 'set to nothing, as Compose passes it' => ['', 4];
        yield 'no number' => ['many', 4];
        yield 'zero' => ['0', 4];
        yield 'below zero' => ['-8', 4];
        yield 'one worker' => ['1', 1];
        yield 'two workers' => ['2', 1];
        yield 'four workers' => ['4', 1];
        yield 'seven workers' => ['7', 1];
        yield 'eight workers' => ['8', 2];
        yield 'sixteen workers' => ['16', 4];
        yield 'with spaces around' => [" 12\n", 3];
        yield 'a large server' => ['64', 16];
    }

    #[DataProvider('sizes')]
    public function testNoMoreExportsThanPlacesAndAGivenBackPlaceIsFreeAtOnce(string $streamWorkers): void
    {
        $places = $this->places($streamWorkers);
        $held = [];
        for ($i = 0; $i < $places->count(); ++$i) {
            self::assertFalse($places->areTaken());
            $place = $places->take();
            self::assertNotNull($place);
            self::assertNotFalse($place);
            $held[] = $place;
        }

        self::assertTrue($places->areTaken());
        self::assertFalse($places->take());
        self::assertFalse($this->places($streamWorkers)->take(), 'another request of this server counts the same places');

        array_pop($held)->release();

        self::assertFalse($places->areTaken(), 'looking takes no place');
        $again = $places->take();
        self::assertNotNull($again);
        self::assertNotFalse($again);
        self::assertTrue($places->areTaken());

        $again->release();
        foreach ($held as $place) {
            $place->release();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function sizes(): iterable
    {
        yield 'one place' => ['1'];
        yield 'still one place' => ['4'];
        yield 'two places' => ['8'];
        yield 'four places' => ['16'];
    }

    public function testAProcessThatWasKilledGivesItsPlaceBack(): void
    {
        $code = <<<'PHP'
            require $argv[1];
            $place = (new App\Service\Project\Export\ProjectExportPlaces(new Psr\Log\NullLogger(), $argv[2], '4'))->take();
            echo false === $place || null === $place ? "none\n" : "held\n";
            sleep(60);
            PHP;
        $autoload = \dirname(__DIR__, 5).'/vendor/autoload.php';
        $export = proc_open([\PHP_BINARY, '-r', $code, '--', $autoload, $this->folder], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($export);
        try {
            self::assertSame("held\n", fgets($pipes[1]));
            self::assertTrue($this->places('4')->areTaken());
        } finally {
            proc_terminate($export, \SIGKILL);
            fclose($pipes[1]);
            proc_close($export);
        }

        self::assertFalse($this->places('4')->areTaken(), 'the system gave the lock back');
        $place = $this->places('4')->take();
        self::assertNotNull($place);
        self::assertNotFalse($place);
        // What the killed process left is taken over and goes with the next export.
        $place->release();
    }

    public function testARequestThatOnlyLooksCostsNoExportItsPlace(): void
    {
        // Another request of this server is in the middle of looking: it holds the only place for a moment.
        $code = <<<'PHP'
            require $argv[1];
            $locks = new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore($argv[2], true));
            $turn = $locks->createLock('project-export-places');
            $turn->acquire(true);
            $place = $locks->createLock('project-export-place-1');
            $place->acquire();
            echo "looking\n";
            usleep(300000);
            $place->release();
            $turn->release();
            PHP;
        $autoload = \dirname(__DIR__, 5).'/vendor/autoload.php';
        $looking = proc_open([\PHP_BINARY, '-r', $code, '--', $autoload, $this->folder], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($looking);
        try {
            self::assertSame("looking\n", fgets($pipes[1]));

            $place = $this->places('4')->take();

            self::assertNotNull($place);
            self::assertNotFalse($place, 'the export waits for the look to end instead of being refused');
            $place->release();
        } finally {
            fclose($pipes[1]);
            proc_close($looking);
        }
    }

    public function testAFolderThatCannotBeWrittenCountsNothingAndSaysSo(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');
        $places = new ProjectExportPlaces($logger, __FILE__.'/no-folder', '4');

        self::assertNull($places->take());
        self::assertFalse($places->areTaken());
    }

    private function places(?string $streamWorkers): ProjectExportPlaces
    {
        return new ProjectExportPlaces(new NullLogger(), $this->folder, $streamWorkers);
    }
}
