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
 * `reader` names who may read the summary or an entry ({@see ApiSessionDigest}).
 * `turn` names the command whose worker sums the session up right now.
 *
 * @phpstan-type Entry array{text: string, reader: int|null, model: string}
 * @phpstan-type Turn array{command: string, token: string, until: int}
 * @phpstan-type State array{start: string, summary: string, reader: int|null, pending: list<Entry>, countSinceRefresh: int, lastRefreshAt: int, chatId: int|null, turn: Turn|null}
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
        'turn' => null,
    ];

    private const TTL_SECONDS = 21600;
    private const PREFIX = 'api_session_summary.';
    private const CHAT_PREFIX = self::PREFIX.'chat.';
    private const COMMAND_PREFIX = self::PREFIX.'command.';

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
            'start' => \is_string($raw['start'] ?? null) ? $raw['start'] : '',
            'summary' => \is_string($raw['summary'] ?? null) ? $raw['summary'] : '',
            'reader' => \is_int($raw['reader'] ?? null) ? $raw['reader'] : null,
            'pending' => \is_array($raw['pending'] ?? null) ? self::entries($raw['pending']) : [],
            'countSinceRefresh' => \is_int($raw['countSinceRefresh'] ?? null) ? $raw['countSinceRefresh'] : 0,
            'lastRefreshAt' => \is_int($raw['lastRefreshAt'] ?? null) ? $raw['lastRefreshAt'] : 0,
            'chatId' => \is_int($raw['chatId'] ?? null) ? $raw['chatId'] : null,
            'turn' => self::turn($raw['turn'] ?? null),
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

    /** Whether the excerpt of this command was written before. It may be in the chat by now, or deleted with it. */
    public function knowsCommand(string $id): bool
    {
        return $this->cache->hasItem(self::COMMAND_PREFIX.$id);
    }

    public function rememberCommand(string $id): void
    {
        $this->save(self::COMMAND_PREFIX.$id, true);
    }

    public function delete(string $key): void
    {
        $this->cache->deleteItem($key);
    }

    /**
     * The chats are deleted. A worker can be summing up one of the sessions
     * right now, and nobody who deletes a chat waits for the model. The worker
     * looks for the chat afterwards.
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
                $entries[] = [
                    'text' => $entry['text'],
                    'reader' => \is_int($entry['reader'] ?? null) ? $entry['reader'] : null,
                    'model' => \is_string($entry['model'] ?? null) ? $entry['model'] : '',
                ];
            }
        }

        return $entries;
    }

    /** @return Turn|null */
    private static function turn(mixed $turn): ?array
    {
        if (!\is_array($turn) || !\is_string($turn['command'] ?? null) || !\is_string($turn['token'] ?? null) || !\is_int($turn['until'] ?? null)) {
            return null;
        }

        return ['command' => $turn['command'], 'token' => $turn['token'], 'until' => $turn['until']];
    }

    private function save(string $key, mixed $value): void
    {
        $item = $this->cache->getItem($key);
        $item->set($value);
        $item->expiresAfter(self::TTL_SECONDS);
        $this->cache->save($item);
    }
}
