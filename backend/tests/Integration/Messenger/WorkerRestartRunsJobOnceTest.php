<?php

declare(strict_types=1);

namespace App\Tests\Integration\Messenger;

use App\Service\Infrastructure\RedisService;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Yaml\Yaml;

/**
 * Two real workers on a real Redis stream: one is in the middle of a job
 * while the other starts, as it does every hour and on every rollout.
 *
 * The test environment swaps every queue for an in-memory one, so the queue
 * options come from messenger.yaml itself.
 */
final class WorkerRestartRunsJobOnceTest extends KernelTestCase
{
    private const VARIABLES = ['SYNAPLAN_SERVER_ID', 'HOSTNAME'];

    /** @var array<string, array{env: mixed, server: mixed, process: string|false}> */
    private array $before = [];

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->before[$name] = [
                'env' => $_ENV[$name] ?? null,
                'server' => $_SERVER[$name] ?? null,
                'process' => getenv($name),
            ];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->cleanup();
        }
        foreach ($this->before as $name => $value) {
            $this->clear($name);
            if (null !== $value['env']) {
                $_ENV[$name] = $value['env'];
            }
            if (null !== $value['server']) {
                $_SERVER[$name] = $value['server'];
            }
            if (false !== $value['process']) {
                putenv($name.'='.$value['process']);
            }
        }

        parent::tearDown();
    }

    #[DataProvider('queues')]
    public function testAJobRunsOnceWhenAnotherWorkerStartsMeanwhile(string $queue): void
    {
        $this->requireRedis();

        $stream = 'test_'.$queue.'_'.bin2hex(random_bytes(6));
        $first = $this->transport($queue, $stream, ['SYNAPLAN_SERVER_ID' => 'web1']);
        $second = $this->transport($queue, $stream, ['SYNAPLAN_SERVER_ID' => 'web2']);
        $first->send(new Envelope(new \stdClass()));

        $runs = [];
        $this->work($first, function () use (&$runs, $second): void {
            $runs[] = 'web1';
            $this->work($second, static function () use (&$runs): void {
                $runs[] = 'web2';
            });
        });

        self::assertSame(['web1'], $runs);
    }

    public function testAWorkerThatWasKilledTakesItsOwnJobUpAgain(): void
    {
        $this->requireRedis();

        $stream = 'test_killed_'.bin2hex(random_bytes(6));
        $killed = $this->transport('async_ai_high', $stream, ['SYNAPLAN_SERVER_ID' => 'web1']);
        $killed->send(new Envelope(new \stdClass()));
        self::assertCount(1, [...$killed->get()]);

        $runs = 0;
        $restarted = $this->transport('async_ai_high', $stream, ['SYNAPLAN_SERVER_ID' => 'web1']);
        $this->work($restarted, static function () use (&$runs): void {
            ++$runs;
        });

        self::assertSame(1, $runs);
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('names')]
    public function testTheNameIsTheServerIdElseTheHostname(array $environment, string $expected): void
    {
        self::assertSame($expected, $this->consumerName($environment));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function names(): iterable
    {
        yield 'the server id wins' => [['SYNAPLAN_SERVER_ID' => 'web1', 'HOSTNAME' => 'c0ffee'], 'web1'];
        yield 'no server id' => [['HOSTNAME' => 'c0ffee'], 'c0ffee'];
        yield 'an empty server id' => [['SYNAPLAN_SERVER_ID' => '', 'HOSTNAME' => 'c0ffee'], 'c0ffee'];
        yield 'neither, outside a container' => [[], 'consumer'];
        yield 'both empty' => [['SYNAPLAN_SERVER_ID' => '', 'HOSTNAME' => ''], 'consumer'];
    }

    /**
     * Every queue a worker reads. `failed` is read by hand, the legacy ones
     * are Doctrine tables.
     *
     * @return iterable<string, array{string}>
     */
    public static function queues(): iterable
    {
        foreach (array_keys(self::configuredTransports()) as $name) {
            if (str_starts_with($name, 'async_')) {
                yield $name => [$name];
            }
        }
    }

    /**
     * @return array<string, array{dsn: string, options?: array<string, mixed>}>
     */
    private static function configuredTransports(): array
    {
        $config = Yaml::parseFile(dirname(__DIR__, 3).'/config/packages/messenger.yaml', Yaml::PARSE_CUSTOM_TAGS);

        return $config['framework']['messenger']['transports'];
    }

    private function requireRedis(): void
    {
        if (!self::getContainer()->get(RedisService::class)->isAvailable()) {
            self::markTestSkipped('Redis is not reachable. CI has one; local dev may not.');
        }
    }

    /**
     * The queue as messenger.yaml configures it, on a stream of its own.
     *
     * @param array<string, string> $environment what the worker's container sets
     */
    private function transport(string $queue, string $stream, array $environment): RedisTransport
    {
        $options = self::configuredTransports()[$queue]['options'] ?? [];
        if ('%app.messenger_consumer%' === ($options['consumer'] ?? null)) {
            $options['consumer'] = $this->consumerName($environment);
        }

        $dsn = $_ENV['REDIS_DSN'] ?? $_SERVER['REDIS_DSN'];
        $this->connections[] = $connection = Connection::fromDsn($dsn.'/'.$stream, $options);

        return new RedisTransport($connection, new PhpSerializer());
    }

    /**
     * @param array<string, string> $environment
     */
    private function consumerName(array $environment): string
    {
        foreach (self::VARIABLES as $name) {
            $this->clear($name);
            if (isset($environment[$name])) {
                $_ENV[$name] = $environment[$name];
            }
        }
        self::ensureKernelShutdown();

        return self::getContainer()->getParameter('app.messenger_consumer');
    }

    private function clear(string $name): void
    {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }

    /**
     * Runs a worker until its queue is empty.
     */
    private function work(RedisTransport $transport, \Closure $job): void
    {
        $bus = new class($job) implements MessageBusInterface {
            public function __construct(private readonly \Closure $job)
            {
            }

            /**
             * @param StampInterface[] $stamps
             */
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                ($this->job)();

                return Envelope::wrap($message, $stamps);
            }
        };

        $events = new EventDispatcher();
        $events->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        (new Worker(['queue' => $transport], $bus, $events))->run(['sleep' => 0]);
    }
}
