<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Chat\Erasure;

use App\Entity\Chat;
use App\Entity\User;
use App\Service\Chat\ChatDeletionService;
use App\Service\Infrastructure\RedisService;
use App\Service\MessagesGateway\ApiSessionStates;
use App\Tests\Trait\ProjectFixturesTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Lock\LockFactory;

/**
 * An API session keeps its summary and its excerpts in Redis, under a key no
 * chat names. The test asks a real Redis for them: the cache of the other
 * tests is a folder.
 */
final class ChatApiSessionInRedisTest extends KernelTestCase
{
    use ProjectFixturesTrait;

    private EntityManagerInterface $em;
    private \Redis $redis;
    private RedisAdapter $cache;
    private ApiSessionStates $states;
    /** What the keys of this test begin with. */
    private string $namespace;
    private User $owner;

    protected function setUp(): void
    {
        self::bootKernel();
        if (!static::getContainer()->get(RedisService::class)->isAvailable()) {
            self::markTestSkipped('Redis is not reachable. This is expected in local dev without a running Redis.');
        }
        $connection = RedisAdapter::createConnection((string) $_SERVER['REDIS_DSN']);
        self::assertInstanceOf(\Redis::class, $connection);
        $this->redis = $connection;
        $this->namespace = 'chat-erasure-'.bin2hex(random_bytes(4));
        $this->cache = new RedisAdapter($this->redis, $this->namespace);
        $this->states = new ApiSessionStates($this->cache, static::getContainer()->get(LockFactory::class));
        static::getContainer()->set(ApiSessionStates::class, $this->states);
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->owner = $this->newUser('chat-erasure-api');
    }

    protected function tearDown(): void
    {
        if (isset($this->cache)) {
            $this->cache->clear();
        }
        parent::tearDown();
    }

    protected function entityManager(): EntityManagerInterface
    {
        return $this->em;
    }

    public function testNoWordOfTheDeletedChatIsLeftInRedis(): void
    {
        [$gone, $goneWord] = $this->session('session-1');
        [$kept, $keptWord] = $this->session('session-2');
        self::assertCount(1, $this->keysWith($goneWord));
        self::assertCount(1, $this->keysNaming($gone));

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->owner->getId(), $gone);

        self::assertSame([], $this->keysWith($goneWord));
        self::assertSame([], $this->keysNaming($gone), 'Nor does anything lead from the deleted chat to the session.');
        $key = ApiSessionStates::key((int) $this->owner->getId(), 'session-1');
        self::assertSame(ApiSessionStates::EMPTY, $this->states->read($key));
        self::assertEqualsWithDelta(microtime(true), $this->states->deletedAt($key), 5, 'A request from before the deletion does not open a new chat.');
        self::assertSame(0.0, $this->states->deletedAt(ApiSessionStates::key((int) $this->owner->getId(), 'session-2')));
        self::assertCount(1, $this->keysWith($keptWord));
        self::assertCount(1, $this->keysNaming($kept));
    }

    public function testASessionThatWentOnInAnotherChatKeepsItsState(): void
    {
        [$gone] = $this->session('session-1');
        [$next, $word] = $this->session('session-1');

        static::getContainer()->get(ChatDeletionService::class)->deleteOwnedChat((int) $this->owner->getId(), $gone);

        self::assertCount(1, $this->keysWith($word));
        self::assertCount(1, $this->keysNaming($next));
    }

    /**
     * @return array{Chat, string} the chat of the session, and the word its state holds
     */
    private function session(string $sessionKey): array
    {
        $chat = (new Chat())->setUserId((int) $this->owner->getId())->setTitle('Coding')->setSource('api');
        $this->em->persist($chat);
        $this->em->flush();
        $word = 'gone'.bin2hex(random_bytes(4));
        $this->states->write(
            ApiSessionStates::key((int) $this->owner->getId(), $sessionKey),
            ['summary' => 'About '.$word, 'pending' => [['text' => 'User: '.$word, 'reader' => null]], 'countSinceRefresh' => 1, 'lastRefreshAt' => time(), 'chatId' => (int) $chat->getId()] + ApiSessionStates::EMPTY,
        );

        return [$chat, $word];
    }

    /**
     * @return list<string>
     */
    private function keysWith(string $word): array
    {
        return array_values(array_filter($this->keys(), fn (string $key): bool => str_contains((string) $this->redis->get($key), $word)));
    }

    /**
     * @return list<string>
     */
    private function keysNaming(Chat $chat): array
    {
        return array_values(array_filter($this->keys(), static fn (string $key): bool => str_ends_with($key, '.'.$chat->getId())));
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        $keys = [];
        $cursor = null;
        do {
            array_push($keys, ...($this->redis->scan($cursor, $this->namespace.'*', 1000) ?: []));
        } while ($cursor > 0);

        return $keys;
    }
}
