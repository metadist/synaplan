<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Service\Http\ClientAddress;
use Symfony\Component\HttpFoundation\Request;

/**
 * The network a request came from, as far as Synaplan can see it.
 *
 * Two requests from the same place count as the same network only when that
 * place is the visitor's own. Behind a reverse proxy the operator did not name
 * every visitor has the address of the proxy, so there an equal address proves
 * nothing ({@see ClientAddress::isVisitors()}).
 */
final readonly class ClientNetwork
{
    private const IPV4_IN_IPV6 = "\0\0\0\0\0\0\0\0\0\0\xff\xff";
    /** Marks a stored network whose address may belong to a proxy. */
    private const SHARED = '?';

    private function __construct(
        /** The address or, for IPv6, the connection, led by its family: "4:" or "6:". */
        public string $place,
        public bool $isOwn,
    ) {
    }

    public static function ofRequest(Request $request): self
    {
        return self::of(ClientAddress::resolve($request) ?? 'unknown', ClientAddress::isVisitors($request));
    }

    /**
     * An IPv6 connection holds a /64, and each program may use another address
     * of it. An IPv4 address written as IPv6 is an IPv4 address.
     *
     * @param bool $isOwn whether the address is known to be the visitor's, not that of a proxy
     */
    public static function of(string $ip, bool $isOwn = true): self
    {
        $packed = @inet_pton($ip);
        $place = match (true) {
            false === $packed, 16 !== \strlen($packed) => '4:'.$ip,
            str_starts_with($packed, self::IPV4_IN_IPV6) => '4:'.inet_ntop(substr($packed, \strlen(self::IPV4_IN_IPV6))),
            default => '6:'.bin2hex(substr($packed, 0, 8)),
        };

        return new self($place, $isOwn);
    }

    /** The network as text, to be stored and compared later. */
    public function id(): string
    {
        return $this->place.($this->isOwn ? '' : self::SHARED);
    }

    /**
     * Whether everything in the list came from this network. False as soon as
     * one is known to be elsewhere. Null when it cannot be told for one of
     * them: it used IPv6 and this is IPv4, or the other way round, or the
     * address may be that of a proxy.
     *
     * Another address is another network even where a proxy may stand in
     * between. A caller can make their address look like that of a proxy, and
     * must not get a milder warning for it.
     *
     * @param list<string> $ids from {@see id()}
     */
    public function isAllOf(array $ids): ?bool
    {
        $isSame = [] !== $ids && $this->isOwn;
        foreach ($ids as $id) {
            $place = rtrim($id, self::SHARED);
            if ($place !== $this->place && $place[0] === $this->place[0]) {
                return false;
            }
            $isSame = $isSame && $id === $this->place;
        }

        return $isSame ? true : null;
    }
}
