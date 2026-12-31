<?php

declare(strict_types=1);

namespace App\Service\Security;

/**
 * Resolver for the test environment only. Tests name hosts that exist
 * nowhere (`files.example.org`, `cloud.example`), and {@see SsrfGuard}
 * refuses a name without an address. Here such a name answers with one
 * public address, so a test reaches its mocked HTTP client.
 *
 * For the names RFC 2606 keeps for tests and examples, the DNS is not asked
 * at all: a lookup that hangs takes longer than some tests wait. A name under
 * `.invalid` stays without an answer. Any other name keeps the answer of the
 * system resolver, and gets the public address only when there is none.
 */
final readonly class FixtureHostResolver implements HostResolver
{
    public const PUBLIC_ADDRESS = '93.184.216.34';

    private const NEVER_RESOLVES = '.invalid';

    private const RESERVED = '/\.(?:example|test)$|(?:^|\.)example\.(?:com|net|org)$/D';

    public function __construct(
        private HostResolver $dns = new DnsHostResolver(),
    ) {
    }

    public function addresses(string $host): array
    {
        if (str_ends_with($host, self::NEVER_RESOLVES)) {
            return [];
        }
        if (1 === preg_match(self::RESERVED, $host)) {
            return [self::PUBLIC_ADDRESS];
        }
        $answers = $this->dns->addresses($host);

        return [] === $answers ? [self::PUBLIC_ADDRESS] : $answers;
    }
}
