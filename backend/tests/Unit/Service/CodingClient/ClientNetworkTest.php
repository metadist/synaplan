<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\CodingClient;

use App\Service\CodingClient\ClientNetwork;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ClientNetworkTest extends TestCase
{
    private const HERE = '4:203.0.113.7';
    private const HERE_BEHIND_A_PROXY = '4:203.0.113.7?';
    private const ELSEWHERE = '4:198.51.100.4';
    private const IPV6 = '6:20010db800010002';

    /** @param list<string> $ids */
    #[DataProvider('comparisons')]
    public function testItSaysNoMoreThanItKnows(array $ids, bool $isOwn, ?bool $expected): void
    {
        self::assertSame($expected, ClientNetwork::of('203.0.113.7', $isOwn)->isAllOf($ids));
    }

    /** @return iterable<string, array{list<string>, bool, ?bool}> */
    public static function comparisons(): iterable
    {
        yield 'the same address' => [[self::HERE], true, true];
        yield 'another address' => [[self::ELSEWHERE], true, false];
        yield 'one of them is another' => [[self::HERE, self::ELSEWHERE], true, false];
        yield 'the other family' => [[self::IPV6], true, null];
        yield 'the other family as well' => [[self::HERE, self::IPV6], true, null];
        yield 'nothing to compare' => [[], true, null];
        yield 'both may be a proxy' => [[self::HERE_BEHIND_A_PROXY], false, null];
        yield 'the other may be a proxy' => [[self::HERE_BEHIND_A_PROXY], true, null];
        yield 'this may be a proxy' => [[self::HERE], false, null];
        yield 'once it may have been a proxy' => [[self::HERE, self::HERE_BEHIND_A_PROXY], true, null];
        yield 'elsewhere, and it pretends to be a proxy' => [[self::ELSEWHERE.'?'], true, false];
    }

    public function testItIsStoredAsTextAndReadBack(): void
    {
        self::assertSame(self::HERE, ClientNetwork::of('203.0.113.7')->id());
        self::assertSame(self::HERE, ClientNetwork::of('::ffff:203.0.113.7')->id());
        self::assertSame(self::HERE_BEHIND_A_PROXY, ClientNetwork::of('203.0.113.7', false)->id());
        self::assertSame(self::HERE, ClientNetwork::of('203.0.113.7', false)->place);
        self::assertSame(self::IPV6, ClientNetwork::of('2001:db8:1:2:ffff::b')->id());
    }

    public function testARequestTellsItsNetwork(): void
    {
        $direct = Request::create('/', server: ['REMOTE_ADDR' => '93.184.216.34']);
        $proxied = Request::create('/', server: ['REMOTE_ADDR' => '93.184.216.34', 'HTTP_X_FORWARDED_FOR' => '81.2.69.160']);
        $nameless = Request::create('/');
        $nameless->server->remove('REMOTE_ADDR');

        self::assertSame('4:93.184.216.34', ClientNetwork::ofRequest($direct)->id());
        self::assertSame('4:93.184.216.34?', ClientNetwork::ofRequest($proxied)->id());
        self::assertSame('4:unknown?', ClientNetwork::ofRequest($nameless)->id());
    }
}
