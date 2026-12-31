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
 * question of the terminal then collects the account, exactly once, and the
 * caller says whether the terminal got its key ({@see finish()}). That a
 * question comes from the terminal, and until when it may wait, is for the
 * caller to know ({@see CodingLoginTickets}).
 *
 * Redis layout, nothing is kept in the database. A decision and the claim on
 * it are each written once and never changed, so two requests at the same
 * moment cannot both win. They outlive the login they belong to: a used code
 * stays used.
 *   coding_login:wait:{CODE}     -> JSON {seen, networks}, until the login lapses
 *   coding_login:decision:{CODE} -> JSON {userId, at}; a denied login names no account
 *   coding_login:taken:{CODE}    -> when a question of the terminal collected the account
 *   coding_login:outcome:{CODE}  -> `connected`, or `expired` when no key could be made
 *   coding_login:starts:{IP}     -> how many logins an address started within the hour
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
    /** Longer than any login can still be open, so that no code is used twice. */
    private const DECIDED_SECONDS = 900;
    private const MAX_STARTS_PER_HOUR = 60;
    private const IPV4_IN_IPV6 = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    private const WAIT = 'coding_login:wait:';
    private const DECISION = 'coding_login:decision:';
    private const TAKEN = 'coding_login:taken:';
    private const OUTCOME = 'coding_login:outcome:';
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
     * A question of the terminal. `Approved` names the account, to one
     * question only; the caller then makes the key and calls
     * {@see finish()}.
     *
     * @param int $expiresAt when the terminal has to give up, as a Unix time
     *
     * @return array{status: CodingLoginStatus, userId: ?int}
     */
    public function poll(string $code, int $expiresAt, string $ip): array
    {
        $now = $this->now();
        $decision = $this->decision($code);
        if (null !== $decision) {
            return $this->collect($code, $decision, $now);
        }
        if ($now >= $expiresAt) {
            return self::answer(CodingLoginStatus::Expired);
        }
        $wait = $this->waiting($code);
        if (null === $wait && !$this->mayStart($ip)) {
            return self::answer(CodingLoginStatus::Denied);
        }
        $wait = ['seen' => $now, 'networks' => self::withNetwork($wait['networks'] ?? [], self::network($ip))];
        $this->redis->set(self::WAIT.$code, json_encode($wait, \JSON_THROW_ON_ERROR), $expiresAt - $now);

        return self::answer(CodingLoginStatus::Waiting);
    }

    /** Says whether the terminal that collected the account got its key. */
    public function finish(string $code, bool $connected): void
    {
        $outcome = $connected ? CodingLoginStatus::Connected : CodingLoginStatus::Expired;
        $this->redis->set(self::OUTCOME.$code, $outcome->value, self::DECIDED_SECONDS);
    }

    public function status(string $code): CodingLoginStatus
    {
        $now = $this->now();
        $decision = $this->decision($code);
        if (null === $decision) {
            $seen = $this->waiting($code)['seen'] ?? null;

            return null === $seen || $now - $seen > self::PRESENT_SECONDS ? CodingLoginStatus::Expired : CodingLoginStatus::Waiting;
        }
        if (null === $decision['userId']) {
            return CodingLoginStatus::Denied;
        }
        $outcome = CodingLoginStatus::tryFrom((string) $this->redis->get(self::OUTCOME.$code));
        $since = (int) ($this->redis->get(self::TAKEN.$code) ?? $decision['at']);

        return $outcome ?? ($now - $since > self::GRANT_SECONDS ? CodingLoginStatus::Expired : CodingLoginStatus::Approved);
    }

    /**
     * Whether the terminal reaches Synaplan from the same address as the
     * browser. A login someone else started and sent as a link does not. Every
     * question of the terminal counts, not only the first. Null when it cannot
     * be told for one of them: it used IPv6 and the browser IPv4, or the other
     * way round.
     */
    public function isSameNetwork(string $code, string $ip): ?bool
    {
        $browser = self::network($ip);
        $networks = $this->waiting($code)['networks'] ?? [];
        $comparable = self::ofSameFamily($networks, $browser);
        if ([] !== $comparable && [$browser] !== $comparable) {
            return false;
        }

        return [$browser] === $networks ? true : null;
    }

    /**
     * Whether the person has to look again before they allow the login. The
     * terminal may have moved since their page told them where it is: what
     * they saw then must have warned them at least as much as this would.
     *
     * @param bool|null $shown what {@see isSameNetwork()} said when they decided
     */
    public function needsAnotherLook(string $code, string $ip, ?bool $shown): bool
    {
        $now = $this->isSameNetwork($code, $ip);

        return true !== $now && false !== $shown && $now !== $shown;
    }

    /** @return bool false when no terminal waits, or the login was decided before */
    public function approve(string $code, int $userId): bool
    {
        return $this->decide($code, $userId);
    }

    /** @return bool false when no terminal waits, or the login was decided before */
    public function deny(string $code): bool
    {
        return $this->decide($code, null);
    }

    private function decide(string $code, ?int $userId): bool
    {
        return CodingLoginStatus::Waiting === $this->status($code)
            && $this->redis->setIfAbsent(self::DECISION.$code, json_encode(['userId' => $userId, 'at' => $this->now()], \JSON_THROW_ON_ERROR), self::DECIDED_SECONDS);
    }

    /**
     * @param array{userId: ?int, at: int} $decision
     *
     * @return array{status: CodingLoginStatus, userId: ?int}
     */
    private function collect(string $code, array $decision, int $now): array
    {
        if (null === $decision['userId']) {
            return self::answer(CodingLoginStatus::Denied);
        }

        return $now - $decision['at'] <= self::GRANT_SECONDS && $this->redis->setIfAbsent(self::TAKEN.$code, (string) $now, self::DECIDED_SECONDS)
            ? self::answer(CodingLoginStatus::Approved, $decision['userId'])
            : self::answer(CodingLoginStatus::Expired);
    }

    /** @return array{userId: ?int, at: int}|null */
    private function decision(string $code): ?array
    {
        $decision = $this->record(self::DECISION.$code);
        $userId = $decision['userId'] ?? null;

        return \is_int($decision['at'] ?? null) ? ['userId' => \is_int($userId) ? $userId : null, 'at' => $decision['at']] : null;
    }

    /** @return array{seen: int, networks: list<string>}|null */
    private function waiting(string $code): ?array
    {
        $wait = $this->record(self::WAIT.$code);

        return \is_int($wait['seen'] ?? null) && \is_array($wait['networks'] ?? null)
            ? ['seen' => $wait['seen'], 'networks' => array_values(array_filter($wait['networks'], is_string(...)))]
            : null;
    }

    /** @return array<array-key, mixed> */
    private function record(string $key): array
    {
        $record = json_decode($this->redis->get($key) ?? '', true);

        return \is_array($record) ? $record : [];
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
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
