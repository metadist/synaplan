<?php

declare(strict_types=1);

namespace App\Service\Api;

use App\Service\Infrastructure\RedisService;

/**
 * The tool calls Synaplan handed to an account, so that a tool result can be
 * told from one a caller made up.
 *
 * A coding client answers a tool call with the whole conversation and the
 * result at its end. Synaplan keeps no conversations for it, and a caller can
 * write any history. The id of the call is what shows that an earlier, counted
 * request led here ({@see OpenAiTurnMeter::admit()}). It counts only in the
 * conversation it was given in, and only until the person says something new
 * ({@see OpenAiChatCaller::$conversation}).
 *
 * Some clients send an id back in a shorter spelling. Both spellings lead to
 * the same call and share its count.
 *
 * Redis layout:
 *   openai_tool_call:{userId}:{hash of conversation and id}             -> how often its result may still come back
 *   openai_tool_call_short:{userId}:{hash of conversation and short id} -> the hash the id itself has
 *
 * Without Redis no id is known, and every request counts as a message.
 */
final readonly class IssuedToolCalls
{
    private const PREFIX = 'openai_tool_call:';
    private const SHORT_PREFIX = 'openai_tool_call_short:';
    /** A person may leave a tool call open overnight before they allow it. */
    private const KEPT_SECONDS = 86_400;
    /** A client sends the same step again when the provider failed or was busy. */
    private const RETURNS = 6;
    /** Kilo Code and OpenCode send the ids of a Mistral model back as their first nine letters and digits, filled up with zeros. */
    private const SHORT_LENGTH = 9;
    /** In one step, so that two requests at the same moment cannot use up each other's last return for nothing. */
    private const TAKE_ONE_OF_EACH = <<<'LUA'
        for _, key in ipairs(KEYS) do
            if tonumber(redis.call('GET', key) or '0') < 1 then
                return 0
            end
        end
        for _, key in ipairs(KEYS) do
            redis.call('DECR', key)
        end
        return 1
        LUA;

    public function __construct(
        private RedisService $redis,
    ) {
    }

    /**
     * Notes the calls of an answer. It has to happen before the answer ends:
     * a client may return a result at once. Some models count their ids anew
     * in each answer, so an id that comes again starts afresh.
     *
     * @param list<string> $ids
     */
    public function issued(int $userId, string $conversation, array $ids): void
    {
        foreach ($ids as $id) {
            $call = self::hash($conversation, $id);
            $this->redis->set(self::PREFIX.$userId.':'.$call, (string) self::RETURNS, self::KEPT_SECONDS);
            $this->redis->set(self::SHORT_PREFIX.$userId.':'.self::hash($conversation, self::shortened($id)), $call, self::KEPT_SECONDS);
        }
    }

    /**
     * Takes one return of each call. False, and nothing is taken, when this
     * account was not given one of them in this conversation, or when one
     * came back too often.
     *
     * @param list<string> $ids
     */
    public function takeReturns(int $userId, string $conversation, array $ids): bool
    {
        $keys = [];
        foreach ($ids as $id) {
            $key = $this->keyOf($userId, self::hash($conversation, $id));
            if (null === $key) {
                return false;
            }
            $keys[$key] = $key;
        }

        return [] !== $keys && 1 === $this->redis->eval(self::TAKE_ONE_OF_EACH, array_values($keys), []);
    }

    /** Where the count of a call is kept, by its id or by the short form of it. */
    private function keyOf(int $userId, string $call): ?string
    {
        $key = self::PREFIX.$userId.':'.$call;
        if (null !== $this->redis->get($key)) {
            return $key;
        }
        $call = $this->redis->get(self::SHORT_PREFIX.$userId.':'.$call);

        return null === $call ? null : self::PREFIX.$userId.':'.$call;
    }

    private static function shortened(string $id): string
    {
        return str_pad(substr((string) preg_replace('/[^a-zA-Z0-9]/', '', $id), 0, self::SHORT_LENGTH), self::SHORT_LENGTH, '0');
    }

    private static function hash(string $conversation, string $id): string
    {
        return hash('sha256', $conversation.'|'.$id);
    }
}
