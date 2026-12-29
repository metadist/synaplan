<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool\Custom;

use App\Service\Tool\Custom\HeaderMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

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
        yield 'two lines of one header keep both values' => [['Accept: application/json', 'Accept: text/plain'], ['Accept' => 'application/json, text/plain']];
        yield 'the case of a header name does not make it another header' => [['Accept: application/json', 'accept: text/plain', 'X-Tenant: acme'], ['Accept' => 'application/json, text/plain', 'X-Tenant' => 'acme']];
        yield 'the pairs of two cookie lines are joined as cookies are' => [['Cookie: session=abc', 'cookie: tenant=acme'], ['Cookie' => 'session=abc; tenant=acme']];
        yield 'a named entry replaces the lines before it' => [['Accept: application/json', 'accept' => 'text/plain'], ['accept' => 'text/plain']];
        yield 'a line replaces the named entry before it' => [['Accept' => 'application/json', 'ACCEPT: text/plain'], ['ACCEPT' => 'text/plain']];
        yield 'a line after a named entry starts the header again' => [['X: a', 'X' => 'b', 'X: c', 'X: d'], ['X' => 'c, d']];
        yield 'of two names for one header the later one is sent' => [['accept' => 'application/json', 'Accept' => 'text/plain'], ['Accept' => 'text/plain']];
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function storedHeaders(): iterable
    {
        yield 'a map' => [['Accept' => 'text/plain', 'X-Tenant' => 'acme']];
        yield 'lines' => [['X-Tenant: acme', 'Authorization:Bearer abc']];
        yield 'two lines of one header' => [['Accept: application/json', 'accept: text/plain']];
        yield 'two cookie lines' => [['Cookie: session=abc', 'Cookie: tenant=acme']];
        yield 'a line, then its name' => [['Accept: application/json', 'Accept' => 'text/plain']];
        yield 'a name, then its line' => [['Accept' => 'application/json', 'Accept: text/plain']];
        yield 'a name between lines' => [['X: a', 'X' => 'b', 'X: c', 'X: d', 'Y: e']];
        yield 'two names that differ in case' => [['accept' => 'application/json', 'Accept' => 'text/plain']];
    }

    /**
     * The request went out with the stored entries as they were before the
     * map was read from them. The map must put the same on the wire.
     *
     * @param array<array-key, mixed> $headers
     */
    #[DataProvider('storedHeaders')]
    public function testTheMapSendsWhatTheHttpClientSentForTheStoredEntries(array $headers): void
    {
        self::assertSame(self::sent($headers), self::sent(HeaderMap::of($headers)));
    }

    /**
     * @param array<array-key, mixed> $headers
     *
     * @return array<string, string> what the HTTP client sends: per header in lower case, its values as one
     */
    private static function sent(array $headers): array
    {
        $sent = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            foreach ($options['normalized_headers'] as $name => $lines) {
                $values = array_map(static fn (string $line): string => ltrim(substr($line, strlen($name) + 1)), $lines);
                $sent[$name] = implode('cookie' === $name ? '; ' : ', ', $values);
            }

            return new MockResponse('');
        });
        $client->request('GET', 'https://tools.example.org/', ['headers' => $headers]);

        return $sent;
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('headers')]
    public function testHeadersAreNamesAndValues(mixed $headers, array $expected): void
    {
        self::assertSame($expected, HeaderMap::of($headers));
    }

    public function testALineIsFilledAsAWholeBeforeItIsRead(): void
    {
        $render = static fn (string $text): string => strtr($text, ['{{name}}' => 'X-Tenant', '{{value}}' => 'acme', '{{line}}' => 'X-Trace: on']);

        self::assertSame(
            ['X-Tenant' => 'acme', 'X-Trace' => 'on', 'Accept' => 'acme'],
            HeaderMap::of(['{{name}}: {{value}}', '{{line}}', 'Accept' => '{{value}}'], $render),
        );
    }

    public function testOfANamedHeaderOnlyTheValueIsFilled(): void
    {
        $render = static fn (string $text): string => strtr($text, ['{{name}}' => 'X-Tenant']);

        self::assertSame(['{{name}}' => 'X-Tenant'], HeaderMap::of(['{{name}}' => '{{name}}'], $render));
    }

    public function testALineThatIsFilledWithoutAColonIsLeftOut(): void
    {
        self::assertSame([], HeaderMap::of(['{{line}}'], static fn (string $text): string => 'acme'));
    }

    /**
     * @return iterable<string, array{list<mixed>, array<string, string>|null}>
     */
    public static function storedLines(): iterable
    {
        yield 'lines become a map' => [['X-Tenant: acme', 'Accept: text/plain'], ['X-Tenant' => 'acme', 'Accept' => 'text/plain']];
        yield 'a template in a value stays a template' => [['X-Tenant: {{input.tenant}}'], ['X-Tenant' => '{{input.tenant}}']];
        yield 'two lines of one header are one entry' => [['Accept: application/json', 'Accept: text/plain'], ['Accept' => 'application/json, text/plain']];
        yield 'a template as the name cannot be an entry' => [['{{input.name}}: acme'], null];
        yield 'a template as the whole line cannot be an entry' => [['X-Tenant: acme', '{{input.line}}'], null];
        yield 'a line without a name cannot be an entry' => [[': acme'], null];
        yield 'something that is no line cannot be an entry' => [[12], null];
    }

    /**
     * @param list<mixed>                $lines
     * @param array<string, string>|null $expected
     */
    #[DataProvider('storedLines')]
    public function testStoredLinesAreWrittenAsAMap(array $lines, ?array $expected): void
    {
        self::assertSame($expected, HeaderMap::savable($lines));
    }
}
