<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Service\Infrastructure\RedisService;
use Symfony\Component\Clock\ClockInterface;

/**
 * Ties a login to the one process that waits for it.
 *
 * On a shared computer other people can read the login command, with its
 * secret, in the list of running programs. So the first question is answered
 * with a proof that only the asking process holds in its memory, and every
 * later one has to bring it. When another process asks with the same command,
 * nobody can tell which of the two the person started. The login then ends
 * and neither gets a key, unless it was collected before that.
 *
 *   coding_login:holder:{CODE} -> the hash of the proof, until the login lapses
 */
final readonly class CodingLoginHolder
{
    private const HOLDER = 'coding_login:holder:';
    /** No hash of a proof, so nobody holds the login any more. */
    private const NOBODY = '-';

    public function __construct(
        private RedisService $redis,
        private CodingLogin $login,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param int    $expiresAt when the terminal has to give up, as a Unix time
     * @param string $proof     what the process was given before; empty for its first question
     *
     * @return string|null the proof for the next question; null when this process does not hold the login
     */
    public function hold(string $code, int $expiresAt, #[\SensitiveParameter] string $proof): ?string
    {
        $left = $expiresAt - $this->clock->now()->getTimestamp();
        if ($left <= 0) {
            return $proof;
        }
        $holder = $this->redis->get(self::HOLDER.$code);
        if (null === $holder) {
            $proof = bin2hex(random_bytes(16));
            if ($this->redis->setIfAbsent(self::HOLDER.$code, self::hash($proof), $left)) {
                return $proof;
            }
        } elseif (hash_equals($holder, self::hash($proof))) {
            return $proof;
        }
        $this->redis->set(self::HOLDER.$code, self::NOBODY, $left);
        $this->login->abandon($code);

        return null;
    }

    private static function hash(#[\SensitiveParameter] string $proof): string
    {
        return hash('sha256', $proof);
    }
}
