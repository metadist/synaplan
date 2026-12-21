<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Http;

use App\Service\Http\AddressBucket;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressBucketTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testBucket(?string $address, string $expected): void
    {
        self::assertSame($expected, AddressBucket::of($address));
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'IPv4 is its own bucket' => ['203.0.113.7', '203.0.113.7'];
        yield 'IPv4 with spaces' => [' 203.0.113.7 ', '203.0.113.7'];
        yield 'IPv6 counts as its /64' => ['2001:db8:1:2:aaaa:bbbb:cccc:dddd', '20010db800010002/64'];
        yield 'another host of the same /64' => ['2001:db8:1:2::1', '20010db800010002/64'];
        yield 'the neighbouring /64 is another bucket' => ['2001:db8:1:3::1', '20010db800010003/64'];
        yield 'IPv4 written as IPv6' => ['::ffff:203.0.113.7', '203.0.113.7'];
        yield 'loopback' => ['::1', '0000000000000000/64'];
        yield 'no address' => [null, AddressBucket::UNKNOWN];
        yield 'empty' => ['', AddressBucket::UNKNOWN];
        yield 'not an address' => ['203.0.113.7, 10.0.0.1', AddressBucket::UNKNOWN];
        yield 'a name' => ['localhost', AddressBucket::UNKNOWN];
    }
}
