<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Service\Infrastructure\RedisService;
use Symfony\Component\Clock\ClockInterface;

/**
 * Signs a terminal in through the browser, for `kilo auth login <address>`.
 *
 * The terminal holds a random code and asks again and again whether the
 * person allowed it ({@see poll()}). The person opens the same code in the
 * browser, where they are signed in, and decides ({@see approve()}). The next
 * question of the terminal then collects the account, exactly once. That a
 * question comes from the terminal is for the caller to check
 * ({@see CodingLoginTickets}).
 *
 * Redis layout, nothing is kept in the database:
 *   coding_login:wait:{CODE}   -> JSON {since, networks}; refreshed by every question, so it is gone soon after the terminal stops
 *   coding_login:grant:{CODE}  -> the id of the account that allowed it
 *   coding_login:result:{CODE} -> `connected` or `denied`; the code is used up
 *   coding_login:starts:{IP}   -> how many logins an address started within the hour
 */
final readonly class CodingLogin
{
    /** Without look-alikes, since a person compares the code on two screens. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const CODE_LENGTH = 12;
    public const CODE_PATTERN = '[2-9A-HJKMNP-TV-Z]{12}';

    /** Seconds between two questions of the terminal. */
    public const POLL_SECONDS = 2;
    /** How long a terminal may wait for the decision. */
    public const MAX_WAIT_SECONDS = 600;

    /** A terminal that has not asked for this long is gone. */
    private const PRESENT_SECONDS = 20;
    /** An allowed login that is not collected is worth nothing after this. */
    private const GRANT_SECONDS = 60;
    private const RESULT_SECONDS = 900;
    private const MAX_STARTS_PER_HOUR = 60;
    private const IPV4_IN_IPV6 = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    private const WAIT = 'coding_login:wait:';
    private const GRANT = 'coding_login:grant:';
    private const RESULT = 'coding_login:result:';
    private const STARTS = 'coding_login:starts:';

    public function __construct(
        private RedisService $redis,
        private ClockInterface $clock,
    ) {
    }

    public static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; ++$i) {
            $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    public static function isCode(string $code): bool
    {
        return 1 === preg_match('/^'.self::CODE_PATTERN.'$/D', $code);
    }

    /**
     * A question of the terminal. The account is named once, to the first
     * question after the person allowed the login.
     *
     * @return array{status: CodingLoginStatus, userId: ?int}
     */
    public function poll(string $code, string $ip): array
    {
        $result = $this->redis->get(self::RESULT.$code);
        if (null !== $result) {
            return self::answer(CodingLoginStatus::Denied->value === $result ? CodingLoginStatus::Denied : CodingLoginStatus::Expired);
        }

        $granted = (int) $this->redis->getAndDelete(self::GRANT.$code);
        if ($granted > 0) {
            $this->redis->set(self::RESULT.$code, CodingLoginStatus::Connected->value, self::RESULT_SECONDS);
            $this->redis->delete(self::WAIT.$code);

            return self::answer(CodingLoginStatus::Connected, $granted);
        }

        $now = $this->clock->now()->getTimestamp();
        $wait = $this->waiting($code);
        if (null === $wait && !$this->mayStart($ip)) {
            return self::answer(CodingLoginStatus::Denied);
        }
        $wait ??= ['since' => $now, 'networks' => []];
        if ($now - $wait['since'] > self::MAX_WAIT_SECONDS) {
            return self::answer(CodingLoginStatus::Expired);
        }
        $wait['networks'] = self::withNetwork($wait['networks'], self::network($ip));
        $this->redis->set(self::WAIT.$code, json_encode($wait, \JSON_THROW_ON_ERROR), self::PRESENT_SECONDS);

        return self::answer(CodingLoginStatus::Waiting);
    }

    public function status(string $code): CodingLoginStatus
    {
        $result = CodingLoginStatus::tryFrom((string) $this->redis->get(self::RESULT.$code));
        if (null !== $result) {
            return $result;
        }
        if (null === $this->waiting($code)) {
            return CodingLoginStatus::Expired;
        }

        return $this->redis->exists(self::GRANT.$code) ? CodingLoginStatus::Approved : CodingLoginStatus::Waiting;
    }

    /**
     * Whether the terminal reaches Synaplan from the same address as the
     * browser. A login someone else started and sent as a link does not. Every
     * question of the terminal counts, not only the first. Null when it cannot
     * be told: one of them may use IPv6 and the other IPv4.
     */
    public function isSameNetwork(string $code, string $ip): ?bool
    {
        $browser = self::network($ip);
        $comparable = self::ofSameFamily($this->waiting($code)['networks'] ?? [], $browser);

        return [] === $comparable ? null : [$browser] === $comparable;
    }

    /** @return bool false when no terminal waits, or the login was decided before */
    public function approve(string $code, int $userId): bool
    {
        return CodingLoginStatus::Waiting === $this->status($code)
            && $this->redis->setIfAbsent(self::GRANT.$code, (string) $userId, self::GRANT_SECONDS);
    }

    /** @return bool false when no terminal waits, or the login was decided before */
    public function deny(string $code): bool
    {
        return CodingLoginStatus::Waiting === $this->status($code)
            && $this->redis->setIfAbsent(self::RESULT.$code, CodingLoginStatus::Denied->value, self::RESULT_SECONDS);
    }

    /** @return array{since: int, networks: list<string>}|null */
    private function waiting(string $code): ?array
    {
        $raw = $this->redis->get(self::WAIT.$code);
        $wait = null === $raw ? null : json_decode($raw, true);

        return \is_array($wait) && \is_int($wait['since'] ?? null) && \is_array($wait['networks'] ?? null)
            ? ['since' => $wait['since'], 'networks' => array_values(array_filter($wait['networks'], is_string(...)))]
            : null;
    }

    private function mayStart(string $ip): bool
    {
        $key = self::STARTS.sha1(self::network($ip));
        $starts = $this->redis->increment($key);
        if (1 === $starts) {
            $this->redis->expire($key, 3600);
        }

        return null === $starts || $starts <= self::MAX_STARTS_PER_HOUR;
    }

    /**
     * The network an address belongs to, led by its family: "4:" or "6:". An
     * IPv6 connection holds a /64, and each program may use another address of
     * it. An IPv4 address written as IPv6 is an IPv4 address.
     */
    private static function network(string $ip): string
    {
        $packed = @inet_pton($ip);
        if (false === $packed || 16 !== \strlen($packed)) {
            return '4:'.$ip;
        }

        return str_starts_with($packed, self::IPV4_IN_IPV6)
            ? '4:'.inet_ntop(substr($packed, \strlen(self::IPV4_IN_IPV6)))
            : '6:'.bin2hex(substr($packed, 0, 8));
    }

    /**
     * Two networks of one family already say that the terminal is not where
     * the browser is, so no more are kept.
     *
     * @param list<string> $networks
     *
     * @return list<string>
     */
    private static function withNetwork(array $networks, string $network): array
    {
        return \in_array($network, $networks, true) || \count(self::ofSameFamily($networks, $network)) > 1
            ? $networks
            : [...$networks, $network];
    }

    /**
     * @param list<string> $networks
     *
     * @return list<string>
     */
    private static function ofSameFamily(array $networks, string $network): array
    {
        return array_values(array_filter($networks, static fn (string $other): bool => $other[0] === $network[0]));
    }

    /** @return array{status: CodingLoginStatus, userId: ?int} */
    private static function answer(CodingLoginStatus $status, ?int $userId = null): array
    {
        return ['status' => $status, 'userId' => $userId];
    }
}
