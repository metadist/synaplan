<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Entity\ApiKey;
use App\Security\ApiKeyScope;
use App\Security\LegacyApiKeyUsageSubscriber;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A legacy key leaves one line per request with its route, so it can later
 * be replaced by a key with only the scopes it uses.
 */
final class LegacyApiKeyUsageSubscriberTest extends TestCase
{
    /** @var list<array{level: mixed, message: string, context: array<array-key, mixed>}> */
    private array $records = [];

    private CacheItemPoolInterface $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    public function testALegacyKeyLogsItsRouteAndStatus(): void
    {
        $this->dispatch($this->key([ApiKeyScope::LEGACY]), 'api_chats_list', 200);

        self::assertCount(1, $this->records);
        self::assertSame('notice', $this->records[0]['level']);
        self::assertSame(LegacyApiKeyUsageSubscriber::MESSAGE, $this->records[0]['message']);
        self::assertSame([
            'key_id' => null,
            'owner_id' => 42,
            'method' => 'GET',
            'route' => 'api_chats_list',
            'status' => 200,
        ], $this->records[0]['context']);
    }

    public function testARequestWithoutARouteIsLoggedAsUnmatched(): void
    {
        $this->dispatch($this->key([ApiKeyScope::LEGACY]), null, 404);

        self::assertSame(LegacyApiKeyUsageSubscriber::UNMATCHED_ROUTE, $this->records[0]['context']['route']);
        self::assertSame(404, $this->records[0]['context']['status']);
    }

    public function testOtherKeysAreNotLogged(): void
    {
        $this->dispatch($this->key(['*']), 'api_chats_list', 200);
        $this->dispatch($this->key(['api']), 'api_chats_list', 403);
        $this->dispatch(null, 'api_chats_list', 200);

        self::assertSame([], $this->records);
    }

    public function testASubRequestIsNotLogged(): void
    {
        $this->dispatch($this->key([ApiKeyScope::LEGACY]), 'api_chats_list', 200, HttpKernelInterface::SUB_REQUEST);

        self::assertSame([], $this->records);
    }

    public function testTheSameCallIsLoggedOnceWithinTheWindow(): void
    {
        $key = $this->key([ApiKeyScope::LEGACY]);

        $this->dispatch($key, 'api_chats_list', 200);
        $this->dispatch($key, 'api_chats_list', 200);
        $this->dispatch($key, 'api_chats_list', 403);
        $this->dispatch($key, 'api_chats_show', 200);

        self::assertSame(
            [['api_chats_list', 200], ['api_chats_list', 403], ['api_chats_show', 200]],
            array_map(static fn (array $record): array => [$record['context']['route'], $record['context']['status']], $this->records),
        );
    }

    public function testAnUnreachableCacheStillLogsAndKeepsTheResponse(): void
    {
        $cache = $this->createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new \RuntimeException('Redis down'));
        $this->cache = $cache;

        $this->dispatch($this->key([ApiKeyScope::LEGACY]), 'api_chats_list', 200);
        $this->dispatch($this->key([ApiKeyScope::LEGACY]), 'api_chats_list', 200);

        self::assertCount(2, $this->records);
    }

    /**
     * @param list<string> $scopes
     */
    private function key(array $scopes): ApiKey
    {
        return (new ApiKey())->setOwnerId(42)->setScopes($scopes);
    }

    private function dispatch(?ApiKey $key, ?string $route, int $status, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $request = Request::create('/api/v1/chats');
        if (null !== $key) {
            $request->attributes->set('api_key', $key);
        }
        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }

        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, new Response('', $status));
        (new LegacyApiKeyUsageSubscriber($this->logger(), $this->cache))->onKernelResponse($event);
    }

    private function logger(): AbstractLogger
    {
        $records = &$this->records;

        return new class($records) extends AbstractLogger {
            /**
             * @param list<array{level: mixed, message: string, context: array<array-key, mixed>}> $records
             */
            public function __construct(private array &$records)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}
