<?php

declare(strict_types=1);

namespace App\Service\MessagesGateway;

use Psr\Cache\CacheItemPoolInterface;

/**
 * What the worker remembers of an API session between two requests: the
 * summary so far and the excerpts that are not in the session's chat yet.
 *
 * Both retell the chat, so they go with it. The state is kept under the
 * session, which nothing in the chat names, so a second entry leads from the
 * chat to it. It lives as long as the state and is written with it.
 *
 * @phpstan-type State array{summary: string, pending: list<string>, countSinceRefresh: int, lastRefreshAt: int, chatId: int|null}
 */
final readonly class ApiSessionStates
{
    public const EMPTY = [
        'summary' => '',
        'pending' => [],
        'countSinceRefresh' => 0,
        'lastRefreshAt' => 0,
        'chatId' => null,
    ];

    private const TTL_SECONDS = 21600;
    private const PREFIX = 'api_session_summary.';
    private const CHAT_PREFIX = self::PREFIX.'chat.';

    public function __construct(
        private CacheItemPoolInterface $cache,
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
            'summary' => \is_string($raw['summary'] ?? null) ? $raw['summary'] : '',
            'pending' => \is_array($raw['pending'] ?? null) ? array_values(array_filter($raw['pending'], 'is_string')) : [],
            'countSinceRefresh' => \is_int($raw['countSinceRefresh'] ?? null) ? $raw['countSinceRefresh'] : 0,
            'lastRefreshAt' => \is_int($raw['lastRefreshAt'] ?? null) ? $raw['lastRefreshAt'] : 0,
            'chatId' => \is_int($raw['chatId'] ?? null) ? $raw['chatId'] : null,
        ];
    }

    /**
     * @param State $state
     */
    public function write(string $key, array $state): void
    {
        $this->save($key, $state);
        if (null !== $state['chatId']) {
            $this->save(self::CHAT_PREFIX.$state['chatId'], $key);
        }
    }

    public function delete(string $key): void
    {
        $this->cache->deleteItem($key);
    }

    /**
     * The chats are deleted. A worker can be summing up one of the sessions
     * right now; it holds a lock while the model answers, and nobody who
     * deletes a chat waits for that. The worker looks for the chat afterwards.
     *
     * @param list<int> $chatIds
     */
    public function forgetChats(array $chatIds): void
    {
        if ([] === $chatIds) {
            return;
        }
        $forget = array_map(static fn (int $chatId): string => self::CHAT_PREFIX.$chatId, $chatIds);
        foreach ($this->cache->getItems($forget) as $item) {
            $key = $item->get();
            // A session can have gone on in another chat, which keeps it.
            if (\is_string($key) && str_starts_with($key, self::PREFIX) && \in_array($this->read($key)['chatId'], $chatIds, true)) {
                $forget[] = $key;
            }
        }
        $this->cache->deleteItems($forget);
    }

    private function save(string $key, mixed $value): void
    {
        $item = $this->cache->getItem($key);
        $item->set($value);
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);
    }
}
