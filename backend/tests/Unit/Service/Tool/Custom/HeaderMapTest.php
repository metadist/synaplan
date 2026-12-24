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
        yield 'two lines of one header keep both values' => [['Accept: application/json', 'Accept: text/plain'], ['Accept' => 'application/json, text/plain']];
        yield 'the case of a header name does not make it another header' => [['Accept: application/json', 'accept: text/plain', 'X-Tenant: acme'], ['Accept' => 'application/json, text/plain', 'X-Tenant' => 'acme']];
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
