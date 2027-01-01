<?php

declare(strict_types=1);

namespace App\Service\Http;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * The one client address for sign-up limits, guest sessions and refresh tokens.
 *
 * Symfony's {@see Request::getClientIp()} already ignores `X-Forwarded-For`
 * unless the immediate peer is a trusted proxy. Cloudflare's
 * `CF-Connecting-IP` is the real client when that hop set it, and a visitor
 * can otherwise send the header themselves to pick a fresh rate-limit bucket.
 * It counts only when a Cloudflare edge in the deployment's trusted-proxy
 * chain handed the request to the application. A local proxy that merely
 * forwards the header, or a Cloudflare range that the deployment did not
 * trust, does not. A list, or anything that is not one IP address, is ignored.
 */
final readonly class ClientAddress
{
    private const RESOLVED_ATTRIBUTE = '_client_address';
    /** Where the worker pools of the production image listen, behind Caddy. */
    private const LOOPBACK = ['127.0.0.0/8', '::1'];
    private const IPV4_IN_IPV6 = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * The trusted Cloudflare edge address, or `false` when there is none.
     * Cached before {@see align()} rewrites `X-Forwarded-For`, so a later
     * {@see cameThroughTrustedCloudflare()} call gives the same answer.
     */
    private const CLOUDFLARE_HOP_ATTRIBUTE = '_client_address_cloudflare_hop';

    /**
     * Published Cloudflare edges (https://www.cloudflare.com/ips/).
     *
     * @var list<string>
     */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    public static function resolve(Request $request): ?string
    {
        $cached = $request->attributes->get(self::RESOLVED_ATTRIBUTE);
        if (is_string($cached) && '' !== $cached) {
            return $cached;
        }

        $cloudflare = self::trustedCloudflareIp($request);
        if (null !== $cloudflare) {
            $request->attributes->set(self::RESOLVED_ATTRIBUTE, $cloudflare);

            return $cloudflare;
        }

        $ip = self::safeClientIp($request);

        return is_string($ip) && '' !== $ip ? $ip : null;
    }

    /**
     * Whether {@see resolve()} is known to be the visitor's own address. When
     * it is not, it may belong to a proxy the deployment did not name in
     * `SYMFONY_TRUSTED_PROXIES`, and then every visitor has it.
     *
     * Two things give such a proxy away. It names somebody else in a header,
     * which is not believed but shows that somebody stands behind it. Or the
     * connection comes from a private address: that is where a proxy on the
     * same host or Docker's own network answers from, with or without a header.
     * A private address a trusted proxy named is the visitor's. The listener
     * inside the production image is no such proxy: it only hands on the
     * address of the connection.
     *
     * A visitor can send such a header themselves and only makes their own
     * address count for less.
     */
    public static function isVisitors(Request $request): bool
    {
        $ip = self::resolve($request);
        if (null === $ip || false === filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (IpUtils::isPrivateIp($ip) && self::isOfTheConnection($ip, $request)) {
            return false;
        }

        foreach (self::namedVisitors($request) as $named) {
            if (null === $named || self::packed($named) !== self::packed($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Make {@see Request::getClientIp()} return {@see resolve()} for the rest
     * of this request, when the deployment trusts `X-Forwarded-For`.
     *
     * Call this before anything reads the client address. It does not enable
     * forwarding on its own: an operator who has not trusted the header keeps
     * Symfony's current rule, and {@see resolve()} is what the limits use.
     *
     * `X-Forwarded-For` becomes `<visitor>, <Cloudflare edge>`. Whatever a
     * visitor put in front is dropped, and so are our own hops behind the
     * edge. The edge stays, because code that walks the header itself (the
     * Demo plugin's edge check) must still find Cloudflare as the first public
     * hop. It is a trusted proxy, so Symfony skips it and returns the visitor.
     * When Cloudflare is the connection itself, `REMOTE_ADDR` already names it
     * and the header holds the visitor alone.
     */
    public static function align(Request $request): void
    {
        $cloudflare = self::trustedCloudflareIp($request);
        if (null === $cloudflare) {
            return;
        }

        $request->attributes->set(self::RESOLVED_ATTRIBUTE, $cloudflare);

        if (0 === (Request::getTrustedHeaderSet() & Request::HEADER_X_FORWARDED_FOR)) {
            return;
        }

        $aligned = self::alignedForwardedFor($request, $cloudflare);
        if ($request->headers->get('X-Forwarded-For') === $aligned) {
            return;
        }

        $request->headers->set('X-Forwarded-For', $aligned);
        if (0 !== (Request::getTrustedHeaderSet() & Request::HEADER_FORWARDED) && $request->headers->has('Forwarded')) {
            $request->headers->remove('Forwarded');
        }
    }

    /**
     * True only when at least one hop in the request's contiguous trusted-proxy
     * suffix is both trusted by the deployment (`SYMFONY_TRUSTED_PROXIES`) and
     * a published Cloudflare edge.
     *
     * Every hop between `REMOTE_ADDR` and that Cloudflare edge must also sit in
     * `SYMFONY_TRUSTED_PROXIES` (for example the worker-pool loopback, the edge
     * reverse proxy and the load balancer). A local proxy that does not trust
     * Cloudflare ranges, an untrusted neighbour container, or a Cloudflare
     * address left of an untrusted hop is refused.
     */
    public static function cameThroughTrustedCloudflare(Request $request): bool
    {
        return null !== self::trustedCloudflareHop($request);
    }

    private static function trustedCloudflareHop(Request $request): ?string
    {
        $cached = $request->attributes->get(self::CLOUDFLARE_HOP_ATTRIBUTE);
        if (false === $cached) {
            return null;
        }
        if (is_string($cached) && '' !== $cached) {
            return $cached;
        }

        $hop = self::walkTrustedCloudflareSuffix($request);
        $request->attributes->set(self::CLOUDFLARE_HOP_ATTRIBUTE, $hop ?? false);

        return $hop;
    }

    private static function alignedForwardedFor(Request $request, string $visitor): string
    {
        $hop = self::trustedCloudflareHop($request);
        $remote = $request->server->get('REMOTE_ADDR');
        $peer = is_string($remote) ? self::normalizeHop($remote) : null;

        return null === $hop || $hop === $peer ? $visitor : $visitor.', '.$hop;
    }

    private static function trustedCloudflareIp(Request $request): ?string
    {
        if (!self::cameThroughTrustedCloudflare($request)) {
            return null;
        }

        $header = $request->headers->get('CF-Connecting-IP');
        if (!is_string($header)) {
            return null;
        }

        $header = trim($header);
        if (
            '' === $header
            || str_contains($header, ',')
            || false === filter_var($header, FILTER_VALIDATE_IP)
            || IpUtils::checkIp($header, Request::getTrustedProxies())
        ) {
            return null;
        }

        return $header;
    }

    /**
     * The Cloudflare edge nearest to the application in the contiguous
     * trusted suffix, or null when an untrusted hop comes first.
     */
    private static function walkTrustedCloudflareSuffix(Request $request): ?string
    {
        $trusted = Request::getTrustedProxies();
        if ([] === $trusted || !$request->isFromTrustedProxy()) {
            return null;
        }

        $chain = self::forwardingChain($request);

        for ($i = count($chain) - 1; $i >= 0; --$i) {
            $hop = $chain[$i];
            if (null === $hop || !IpUtils::checkIp($hop, $trusted)) {
                return null;
            }
            if (IpUtils::checkIp($hop, self::CLOUDFLARE_RANGES)) {
                return $hop;
            }
        }

        return null;
    }

    /**
     * Non-empty malformed tokens stay in the chain as `null` so a garbage value
     * breaks the contiguous trusted suffix instead of bridging over an untrusted hop.
     *
     * @return list<?string>
     */
    private static function forwardingChain(Request $request): array
    {
        $chain = [];
        $trustsForwardedFor = 0 !== (Request::getTrustedHeaderSet() & Request::HEADER_X_FORWARDED_FOR);
        if ($trustsForwardedFor && $request->headers->has('X-Forwarded-For')) {
            foreach (explode(',', (string) $request->headers->get('X-Forwarded-For')) as $part) {
                if ('' === trim($part)) {
                    continue;
                }
                $chain[] = self::normalizeHop($part);
            }
        }

        $remote = $request->server->get('REMOTE_ADDR');
        if (is_string($remote) && '' !== trim($remote)) {
            $chain[] = self::normalizeHop($remote);
        }

        return $chain;
    }

    /** Whether no proxy named this address: it is the one that connected to this host. */
    private static function isOfTheConnection(string $ip, Request $request): bool
    {
        if ($ip === $request->server->get('REMOTE_ADDR')) {
            return true;
        }
        $hops = array_filter(self::forwardingChain($request), static fn (?string $hop): bool => null !== $hop && !IpUtils::checkIp($hop, self::LOOPBACK));

        return $ip === (array_last($hops) ?? $ip);
    }

    /**
     * Whom the forwarding headers name as the visitor, whether or not they are
     * trusted. Null stands for a value that is no address. `X-Real-IP` counts
     * only on its own: in a chain of proxies the inner one writes the address
     * of the outer one there.
     *
     * @return list<?string>
     */
    private static function namedVisitors(Request $request): array
    {
        $named = [];
        $forwardedFor = trim((string) $request->headers->get('X-Forwarded-For', ''), ", \t");
        if ('' !== $forwardedFor) {
            $named[] = self::normalizeHop(explode(',', $forwardedFor)[0]);
        }
        if (1 === preg_match('/(?:^|[;,\s])for="?([^";,]+)/i', (string) $request->headers->get('Forwarded', ''), $forwarded)) {
            $named[] = self::normalizeHop($forwarded[1]);
        }
        $cloudflare = (string) $request->headers->get('CF-Connecting-IP', '');
        if ('' !== $cloudflare) {
            $named[] = self::normalizeHop($cloudflare);
        }
        $realIp = (string) $request->headers->get('X-Real-IP', '');
        if ([] === $named && '' !== $realIp) {
            $named[] = self::normalizeHop($realIp);
        }

        return $named;
    }

    /** An address as bytes, so that two spellings of it are equal. An IPv4 address written as IPv6 is an IPv4 address. */
    private static function packed(string $ip): string
    {
        $packed = (string) inet_pton($ip);

        return 16 === strlen($packed) && str_starts_with($packed, self::IPV4_IN_IPV6) ? substr($packed, strlen(self::IPV4_IN_IPV6)) : $packed;
    }

    private static function normalizeHop(string $raw): ?string
    {
        $ip = trim($raw);
        if (str_starts_with($ip, '[')) {
            $end = strpos($ip, ']', 1);
            $ip = false === $end ? '' : substr($ip, 1, $end - 1);
        } elseif (str_contains($ip, '.') && 1 === substr_count($ip, ':')) {
            $ip = (string) strstr($ip, ':', true);
        }

        return false !== filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    private static function safeClientIp(Request $request): ?string
    {
        try {
            return $request->getClientIp();
        } catch (\Throwable) {
            $remote = $request->server->get('REMOTE_ADDR');

            return is_string($remote) && '' !== $remote ? $remote : null;
        }
    }
}
