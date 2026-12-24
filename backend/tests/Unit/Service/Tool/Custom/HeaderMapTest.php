<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Custom;

use App\Service\Tool\Custom\HeaderMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HeaderMapTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, array<string, string>}>
     */
    public static function headers(): iterable
    {
        yield 'a map stays as it is' => [['Accept' => 'text/plain', 'X-Tenant' => 'acme'], ['Accept' => 'text/plain', 'X-Tenant' => 'acme']];
        yield 'none' => [[], []];
        yield 'not set' => [null, []];
        yield 'a text is no headers' => ['X-Tenant: acme', []];
        yield 'lines are read as the HTTP client reads them' => [['X-Tenant: acme', 'Authorization:Bearer abc'], ['X-Tenant' => 'acme', 'Authorization' => 'Bearer abc']];
        yield 'only the first colon ends the name' => [['X-When: 10:30'], ['X-When' => '10:30']];
        yield 'a line without a name is left out' => [['acme', ': acme', 12], []];
        yield 'lines and names together' => [['X-Tenant: acme', 'Accept' => 'text/plain'], ['X-Tenant' => 'acme', 'Accept' => 'text/plain']];
        yield 'a number is its text, a list is nothing' => [['X-Count' => 3, 'X-List' => ['a']], ['X-Count' => '3', 'X-List' => '']];
        yield 'an object, as an approval holds it right after it was created' => [(object) ['Accept' => 'text/plain'], ['Accept' => 'text/plain']];
        yield 'an empty object' => [new \stdClass(), []];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('headers')]
    public function testHeadersAreNamesAndValues(mixed $headers, array $expected): void
    {
        self::assertSame($expected, HeaderMap::of($headers));
    }
}
