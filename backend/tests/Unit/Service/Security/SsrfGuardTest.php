<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Security;

use App\Service\Security\BlockedAddressException;
use App\Service\Security\HostResolver;
use App\Service\Security\SsrfGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SsrfGuardTest extends TestCase
{
    private SsrfGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new SsrfGuard();
    }

    /** @return list<array{0: string}> */
    public static function blockedUrls(): array
    {
        return [
            ['http://localhost/admin'],
            ['http://LOCALHOST:8080/x'],
            ['http://sub.localhost/x'],
            ['http://127.0.0.1/secrets'],
            ['http://127.8.9.10/'],
            ['http://10.0.0.5/internal'],
            ['http://172.16.0.1/'],
            ['http://172.31.255.255/'],
            ['http://192.168.1.1/router'],
            ['http://169.254.169.254/latest/meta-data'],
            ['http://0.0.0.0/'],
            ['http://[::1]/'],
            ['http://[fd00::1]/'],
            ['http://[fe80::1]/'],
            ['ftp://example.com/file'],
            ['file:///etc/passwd'],
            ['gopher://example.com/'],
            ['not a url at all'],
            ['http:///missing-host'],
        ];
    }

    #[DataProvider('blockedUrls')]
    public function testBlocksPrivateReservedAndNonHttpTargets(string $url): void
    {
        self::assertTrue($this->guard->isBlockedUrl($url), "expected blocked: {$url}");
    }

    /** @return list<array{0: string}> */
    public static function allowedIps(): array
    {
        return [
            ['http://93.184.216.34/'],   // example.com's public v4
            ['https://8.8.8.8/dns'],
            ['https://[2606:4700:4700::1111]/'],
        ];
    }

    #[DataProvider('allowedIps')]
    public function testAllowsPublicLiteralIps(string $url): void
    {
        self::assertFalse($this->guard->isBlockedUrl($url), "expected allowed: {$url}");
    }

    public function testBlockedIpClassifierCoversPrivateAndReservedRanges(): void
    {
        self::assertTrue($this->guard->isBlockedIp('10.1.2.3'));
        self::assertTrue($this->guard->isBlockedIp('192.168.0.10'));
        self::assertTrue($this->guard->isBlockedIp('172.20.1.1'));
        self::assertTrue($this->guard->isBlockedIp('127.0.0.1'));
        self::assertTrue($this->guard->isBlockedIp('169.254.10.10'));
        self::assertTrue($this->guard->isBlockedIp('0.1.2.3'));
        self::assertTrue($this->guard->isBlockedIp('::1'));
        self::assertTrue($this->guard->isBlockedIp('fd12:3456::1'));

        self::assertFalse($this->guard->isBlockedIp('93.184.216.34'));
        self::assertFalse($this->guard->isBlockedIp('2606:4700:4700::1111'));
    }

    /**
     * Ranges that are not globally routable but slip past NO_PRIV_RANGE +
     * NO_RES_RANGE alone: shared address space (CGNAT, overlay VPNs such as
     * Tailscale), 192.0.0/24, benchmarking, documentation, 6to4.
     */
    public function testBlockedIpClassifierCoversNonGlobalRanges(): void
    {
        self::assertTrue($this->guard->isBlockedIp('100.64.0.1'));
        self::assertTrue($this->guard->isBlockedIp('100.127.255.254'));
        self::assertTrue($this->guard->isBlockedIp('192.0.0.1'));
        self::assertTrue($this->guard->isBlockedIp('198.18.0.1'));
        self::assertTrue($this->guard->isBlockedIp('2001:db8::1'));
        self::assertTrue($this->guard->isBlockedIp('2002:7f00:1::1'));

        self::assertFalse($this->guard->isBlockedIp('100.63.255.255'));
        self::assertFalse($this->guard->isBlockedIp('100.128.0.1'));
        self::assertFalse($this->guard->isBlockedIp('8.8.8.8'));
    }

    public function testPinnedIpsReturnsPublicLiteralAndDropsPrivate(): void
    {
        self::assertSame(['8.8.8.8'], $this->guard->pinnedIps('8.8.8.8'));
        self::assertSame([], $this->guard->pinnedIps('10.1.2.3'));
        self::assertSame([], $this->guard->pinnedIps('localhost'));
    }

    public function testPinnedResolveOptionLeavesLiteralIpsAlone(): void
    {
        self::assertSame([], $this->guard->pinnedResolveOption('https://8.8.8.8/page'));
        self::assertSame([], $this->guard->pinnedResolveOption('https://[2001:4860:4860::8888]/page'));
        self::assertSame([], $this->guard->pinnedResolveOption('not a url'));
    }

    #[DataProvider('namesWithoutAPublicAddress')]
    public function testPinnedResolveOptionRefusesANameItCannotPin(string $url): void
    {
        $this->expectException(BlockedAddressException::class);

        $this->guard->pinnedResolveOption($url);
    }

    /** @return iterable<string, array{string}> */
    public static function namesWithoutAPublicAddress(): iterable
    {
        yield 'resolves to loopback' => ['https://localhost/page'];
        yield 'does not resolve' => ['https://no-such-host.invalid/page'];
    }

    public function testANameThatStopsResolvingAfterTheCheckIsNotSentUnpinned(): void
    {
        $resolver = new class implements HostResolver {
            private int $lookups = 0;

            public function addresses(string $host): array
            {
                return 1 === ++$this->lookups ? ['93.184.216.34'] : [];
            }
        };
        $guard = new SsrfGuard($resolver);

        self::assertFalse($guard->isBlockedUrl('https://rebind.example/page'));
        $this->expectException(BlockedAddressException::class);
        $guard->pinnedResolveOption('https://rebind.example/page');
    }

    public function testThePinCoversTheHostAsWrittenAndAsTheClientSendsIt(): void
    {
        $guard = new SsrfGuard(new class implements HostResolver {
            public function addresses(string $host): array
            {
                return ['93.184.216.34'];
            }
        });

        self::assertSame(
            ['resolve' => ['Bücher.Example' => '93.184.216.34', 'xn--bcher-kva.example' => '93.184.216.34']],
            $guard->pinnedResolveOption('https://Bücher.Example/page'),
        );
    }

    /**
     * The operator-network mode is for addresses an administrator configures
     * (a self-hosted gateway). It keeps the operator's own ranges and nothing
     * else: link-local — where cloud metadata answers — stays blocked.
     */
    public function testOperatorNetworkModeKeepsPrivateRangesOnly(): void
    {
        foreach (['10.1.2.3', '172.16.0.1', '172.31.255.255', '192.168.0.10', '127.0.0.1', '127.8.9.10', '100.64.0.1', '100.127.255.254', '::1', 'fd12:3456::1', 'fc00::1'] as $ip) {
            self::assertTrue($this->guard->isOperatorNetworkIp($ip), "operator range: {$ip}");
            self::assertFalse($this->guard->isBlockedIp($ip, allowOperatorNetwork: true), "allowed with operator network: {$ip}");
            self::assertTrue($this->guard->isBlockedIp($ip), "still blocked by default: {$ip}");
        }

        foreach (['169.254.169.254', '169.254.10.10', 'fe80::1', '0.0.0.0', '0.1.2.3', '192.0.0.1', '192.0.2.1', '198.18.0.1', '255.255.255.255', '2001:db8::1', '2002:7f00:1::1', '::'] as $ip) {
            self::assertFalse($this->guard->isOperatorNetworkIp($ip), "not an operator range: {$ip}");
            self::assertTrue($this->guard->isBlockedIp($ip, allowOperatorNetwork: true), "blocked even with operator network: {$ip}");
        }

        foreach (['172.15.255.255', '172.32.0.0', '100.63.255.255', '100.128.0.1', '8.8.8.8', '2606:4700:4700::1111'] as $ip) {
            self::assertFalse($this->guard->isOperatorNetworkIp($ip), "public, not an operator range: {$ip}");
            self::assertFalse($this->guard->isBlockedIp($ip, allowOperatorNetwork: true), "public stays allowed: {$ip}");
        }

        self::assertFalse($this->guard->isOperatorNetworkIp('not-an-ip'));
        self::assertFalse($this->guard->isOperatorNetworkIp(''));
    }

    public function testPinnedIpsWithOperatorNetworkKeepsPrivateLiteralsAndDropsLinkLocal(): void
    {
        self::assertSame(['10.1.2.3'], $this->guard->pinnedIps('10.1.2.3', allowOperatorNetwork: true));
        self::assertSame(['127.0.0.1'], $this->guard->pinnedIps('127.0.0.1', allowOperatorNetwork: true));
        self::assertSame(['fd00::1'], $this->guard->pinnedIps('[fd00::1]', allowOperatorNetwork: true));
        self::assertSame(['8.8.8.8'], $this->guard->pinnedIps('8.8.8.8', allowOperatorNetwork: true));
        self::assertSame([], $this->guard->pinnedIps('169.254.169.254', allowOperatorNetwork: true));
        self::assertSame([], $this->guard->pinnedIps('[fe80::1]', allowOperatorNetwork: true));
    }

    /**
     * A host the operator named in the configuration may be in the operator's
     * own network; the same host from a caller may not.
     */
    public function testBlockedHostWithOperatorNetworkKeepsPrivateLiteralsAndRefusesLinkLocal(): void
    {
        foreach (['10.1.2.3', '192.168.0.10', '[fd00::1]'] as $host) {
            self::assertFalse($this->guard->isBlockedHost($host, allowOperatorNetwork: true), "allowed with operator network: {$host}");
            self::assertTrue($this->guard->isBlockedHost($host), "still blocked by default: {$host}");
        }

        foreach (['169.254.169.254', '[fe80::1]', '0.0.0.0', 'localhost'] as $host) {
            self::assertTrue($this->guard->isBlockedHost($host, allowOperatorNetwork: true), "blocked even with operator network: {$host}");
        }
    }

    /**
     * Spellings the resolver does not answer for but the HTTP client dials
     * as an internal address: hex, octal, short and integer IPv4, digits and
     * dots IDNA maps to ASCII, a trailing root dot.
     *
     * @return list<array{0: string}>
     */
    public static function disguisedInternalHosts(): array
    {
        return [
            ['0x7f.0x0.0x0.0x1'],
            ['0x7f.1'],
            ['0x7f.0.0.1'],
            ['0177.0.0.1'],
            ['0xac.0x12.0x0.0xb'],
            ['0xa9.0xfe.0xa9.0xfe'],
            ['2130706433'],
            ['127.1'],
            ['0x7f000001'],
            ['①②⑦.0.0.1'],
            ['127。0。0。1'],
            ['１２７.０.０.１'],
            ['127.0.0.1.'],
            ['localhost.'],
            ['[::ffff:127.0.0.1]'],
            ['[::ffff:7f00:1]'],
            ['[64:ff9b::7f00:1]'],
            ['[64:ff9b::a9fe:a9fe]'],
            ['[64:ff9b::a00:1]'],
        ];
    }

    #[DataProvider('disguisedInternalHosts')]
    public function testBlocksInternalAddressesInAnySpelling(string $host): void
    {
        self::assertTrue($this->guard->isBlockedHost($host), "expected blocked host: {$host}");
        self::assertTrue($this->guard->isBlockedUrl('http://'.$host.':6333/collections'), "expected blocked URL: {$host}");
        self::assertSame([], $this->guard->pinnedIps($host), "nothing to pin: {$host}");
    }

    public function testAnUnreadableSpellingStaysBlockedForAnOperator(): void
    {
        foreach (['0x7f.1', '0xac.0x12.0x0.0xb', '2130706433', '127.1'] as $host) {
            self::assertTrue($this->guard->isBlockedHost($host, allowOperatorNetwork: true), "blocked for an operator: {$host}");
            self::assertSame([], $this->guard->pinnedIps($host, allowOperatorNetwork: true), "nothing to pin: {$host}");
        }
    }

    public function testRefusesANameWithoutAnAddress(): void
    {
        self::assertTrue($this->guard->isBlockedHost('no-such-host.invalid'));
        self::assertTrue($this->guard->isBlockedHost('no-such-host.invalid', allowOperatorNetwork: true));
        self::assertTrue($this->guard->isBlockedUrl('https://no-such-host.invalid/page'));
        self::assertSame([], $this->guard->pinnedIps('no-such-host.invalid'));
    }

    public function testOnlyANameJudgedByItsAnswersCanHaveNoAnswer(): void
    {
        $guard = new SsrfGuard(new class implements HostResolver {
            public function addresses(string $host): array
            {
                return match ($host) {
                    'public.example' => ['93.184.215.14'],
                    'internal.example' => ['10.0.0.5'],
                    default => [],
                };
            }
        });

        self::assertTrue($guard->hasNoAnswer('gone.example'));
        self::assertTrue($guard->hasNoAnswer('GONE.example.'), 'Read as the guard reads it.');
        foreach (['public.example', 'internal.example', 'localhost', 'keys.localhost', '2130706433', '0x7f.1', '127.0.0.1', '[::1]', ''] as $host) {
            self::assertFalse($guard->hasNoAnswer($host), "judged without DNS or by its answers: {$host}");
        }
    }

    public function testNat64LiteralFollowsTheEmbeddedIpv4Address(): void
    {
        self::assertTrue($this->guard->isBlockedIp('64:ff9b::7f00:1'));
        self::assertTrue($this->guard->isBlockedIp('64:ff9b::c0a8:101'));
        self::assertTrue($this->guard->isBlockedIp('64:ff9b::a00:1', allowOperatorNetwork: true));
        self::assertFalse($this->guard->isBlockedIp('64:ff9b::808:808'));
    }

    public function testFullWidthSpellingOfAPublicAddressIsReadAsThatAddress(): void
    {
        self::assertFalse($this->guard->isBlockedHost('８.８.８.８'));
        self::assertSame(['8.8.8.8'], $this->guard->pinnedIps('８.８.８.８'));
        self::assertFalse($this->guard->isBlockedHost('8.8.8.8.'));
    }
}
