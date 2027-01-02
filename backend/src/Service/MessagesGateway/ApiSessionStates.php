<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * What the worker remembers of an API session between two requests: the
 * summary so far and the excerpts it does not cover yet.
 *
 * Both retell the chat, so they go with it. The state is kept under the
 * session, which nothing in the chat names, so a second entry leads from the
 * chat to it. When the chat is deleted, a third one says when: requests
 * answered before that can still be in the queue, and do not come back. Those
 * two hold no word of the chat, and outlive the state.
 *
 * `reader` names who may read the summary or an entry ({@see ApiSessionDigest}).
 * `turn` names the request whose worker sums the session up right now.
 *
 * @phpstan-type Entry array{text: string, reader: int|null}
 * @phpstan-type Turn array{request: int, token: string, until: int}
 * @phpstan-type State array{start: string, summary: string, reader: int|null, pending: list<Entry>, countSinceRefresh: int, lastRefreshAt: int, chatId: int|null, chatMadeAt: int, turn: Turn|null}
 */
final readonly class ApiSessionStates
{
    public const EMPTY = [
        'start' => '',
        'summary' => '',
        'reader' => null,
        'pending' => [],
        'countSinceRefresh' => 0,
        'lastRefreshAt' => 0,
        'chatId' => null,
        'chatMadeAt' => 0,
        'turn' => null,
    ];

    private const TTL_SECONDS = 21600;
    /** A request that failed can be handed out again by hand much later. */
    private const TRACE_TTL_SECONDS = 2592000;
    private const LOCK_SECONDS = 15.0;
    private const PREFIX = 'api_session_summary.';
    private const CHAT_PREFIX = self::PREFIX.'chat.';
    private const DELETED_SUFFIX = '.deleted';

    public function __construct(
        private CacheItemPoolInterface $cache,
        private LockFactory $lockFactory,
    ) {
    }

    public static function key(int $userId, string $sessionKey): string
    {
        return self::PREFIX.hash('sha256', $userId.'|'.$sessionKey);
    }

    /**
     * @return State
     */
    public function read(string $key): array
    {
        $raw = $this->cache->getItem($key)->get();
        if (!\is_array($raw)) {
            return self::EMPTY;
        }

        return [
            'start' => \is_string($raw['start'] ?? null) ? $raw['start'] : '',
            'summary' => \is_string($raw['summary'] ?? null) ? $raw['summary'] : '',
            'reader' => \is_int($raw['reader'] ?? null) ? $raw['reader'] : null,
            'pending' => \is_array($raw['pending'] ?? null) ? self::entries($raw['pending']) : [],
            'countSinceRefresh' => \is_int($raw['countSinceRefresh'] ?? null) ? $raw['countSinceRefresh'] : 0,
            'lastRefreshAt' => \is_int($raw['lastRefreshAt'] ?? null) ? $raw['lastRefreshAt'] : 0,
            'chatId' => \is_int($raw['chatId'] ?? null) ? $raw['chatId'] : null,
            'chatMadeAt' => \is_int($raw['chatMadeAt'] ?? null) ? $raw['chatMadeAt'] : 0,
            'turn' => self::turn($raw['turn'] ?? null),
        ];
    }

    /**
     * Lets nobody else read and write the state of the session meanwhile. Not
     * for as long as a model takes: whoever deletes a chat waits for it.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function locked(string $key, \Closure $work): mixed
    {
        $lock = $this->lockFactory->createLock('lock_'.$key, ttl: self::LOCK_SECONDS);
        $lock->acquire(true);
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * @param State $state
     */
    public function write(string $key, array $state): void
    {
        // First what leads to the state. Otherwise it could be there and not be found.
        if (null !== $state['chatId']) {
            $this->save(self::CHAT_PREFIX.$state['chatId'], $key, self::TRACE_TTL_SECONDS);
        }
        $this->save($key, $state, self::TTL_SECONDS);
    }

    /** When the chat of the session was deleted last, with the fraction of the second; 0 for never. */
    public function deletedAt(string $key): float
    {
        $at = $this->cache->getItem($key.self::DELETED_SUFFIX)->get();

        return \is_float($at) ? $at : 0.0;
    }

    /**
     * The chat of the session is deleted. Inside {@see locked()}.
     *
     * @return bool false when Redis did not take all of it
     */
    public function forget(string $key): bool
    {
        $isStored = $this->save($key.self::DELETED_SUFFIX, microtime(true), self::TRACE_TTL_SECONDS);

        // No word of the chat stays, whatever became of the time.
        return $this->cache->deleteItem($key) && $isStored;
    }

    /**
     * The chats are deleted. A worker can be summing up one of the sessions
     * right now, and nobody who deletes a chat waits for the model. The worker
     * looks for the chat afterwards.
     *
     * @param list<int> $chatIds
     *
     * @throws \RuntimeException when Redis did not take all of it; every session was tried
     */
    public function forgetChats(array $chatIds): void
    {
        if ([] === $chatIds) {
            return;
        }
        $names = array_map(static fn (int $chatId): string => self::CHAT_PREFIX.$chatId, $chatIds);
        $isDone = true;
        foreach ($this->cache->getItems($names) as $item) {
            $key = $item->get();
            if (!\is_string($key) || !str_starts_with($key, self::PREFIX)) {
                continue;
            }
            $isDone = $this->locked($key, function () use ($key, $chatIds): bool {
                // A session can have gone on in another chat, which keeps it. None
                // is named when the state expired, or its worker died before it was written.
                $chatId = $this->read($key)['chatId'];

                return (null !== $chatId && !\in_array($chatId, $chatIds, true)) || $this->forget($key);
            }) && $isDone;
        }
        if (!$this->cache->deleteItems($names) || !$isDone) {
            throw new \RuntimeException('Redis did not take the deletion of a session chat.');
        }
    }

    /**
     * @param array<array-key, mixed> $pending
     *
     * @return list<Entry>
     */
    private static function entries(array $pending): array
    {
        $entries = [];
        foreach ($pending as $entry) {
            // The release before kept the text alone; the model of the account read it.
            $entry = \is_array($entry) ? $entry : ['text' => $entry];
            if (\is_string($entry['text'] ?? null)) {
                $entries[] = ['text' => $entry['text'], 'reader' => \is_int($entry['reader'] ?? null) ? $entry['reader'] : null];
            }
        }

        return $entries;
    }

    /** @return Turn|null */
    private static function turn(mixed $turn): ?array
    {
        if (!\is_array($turn) || !\is_int($turn['request'] ?? null) || !\is_string($turn['token'] ?? null) || !\is_int($turn['until'] ?? null)) {
            return null;
        }

        return ['request' => $turn['request'], 'token' => $turn['token'], 'until' => $turn['until']];
    }

    private function save(string $key, mixed $value, int $seconds): bool
    {
        $item = $this->cache->getItem($key);
        $item->set($value);
        $item->expiresAfter($seconds);

        return $this->cache->save($item);
    }
}
