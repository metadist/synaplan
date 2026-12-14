<?php

declare(strict_types=1);

namespace App\Tests\Unit\AI\Tool;

use App\AI\Tool\ToolArguments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolArgumentsTest extends TestCase
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'query' => ['type' => 'string'],
            'limit' => ['type' => 'integer'],
            'mode' => ['type' => 'string', 'enum' => ['fast', 'deep']],
            'ids' => ['type' => 'array'],
            'exact' => ['type' => ['boolean', 'null']],
        ],
        'required' => ['query'],
        'additionalProperties' => false,
    ];

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function fitting(): iterable
    {
        yield 'only the required one' => [['query' => 'oak']];
        yield 'every declared one' => [['query' => 'oak', 'limit' => 3, 'mode' => 'deep', 'ids' => ['a'], 'exact' => null]];
        yield 'a whole number written as a float' => [['query' => 'oak', 'limit' => 3.0]];
    }

    /**
     * @param array<mixed> $args
     */
    #[DataProvider('fitting')]
    public function testArgumentsOfTheSchemaFit(array $args): void
    {
        self::assertNull(ToolArguments::problem($args, self::SCHEMA));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function outside(): iterable
    {
        yield 'the required one is missing' => [['limit' => 3]];
        yield 'a list instead of an object' => [['oak']];
        yield 'a wrong type' => [['query' => ['oak']]];
        yield 'a number as text' => [['query' => 'oak', 'limit' => '3']];
        yield 'a value outside the enum' => [['query' => 'oak', 'mode' => 'wild']];
        yield 'a name the tool does not have' => [['query' => 'oak', 'path' => '/etc/passwd']];
        yield 'an object instead of a list' => [['query' => 'oak', 'ids' => ['a' => 1]]];
    }

    /**
     * @param array<mixed> $args
     */
    #[DataProvider('outside')]
    public function testArgumentsOutsideTheSchemaAreNamed(array $args): void
    {
        self::assertIsString(ToolArguments::problem($args, self::SCHEMA));
    }

    public function testANearValueIsFittedToItsDeclaredType(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'id' => ['type' => 'integer'],
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'ratio' => ['type' => 'number'],
            'exact' => ['type' => 'boolean'],
            'query' => ['type' => 'string'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]];

        $fitted = ToolArguments::fitted(['id' => ' 112 ', 'ids' => '7', 'ratio' => '0.5', 'exact' => 'TRUE', 'query' => '12', 'tags' => ['3']], $schema);

        self::assertSame(['id' => 112, 'ids' => [7], 'ratio' => 0.5, 'exact' => true, 'query' => '12', 'tags' => ['3']], $fitted);
        self::assertNull(ToolArguments::problem($fitted, $schema));
    }

    public function testAValueThatIsNotNearStaysAndIsNamed(): void
    {
        $schema = ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'ids' => ['type' => 'array', 'items' => ['type' => 'integer']], 'mode' => ['type' => 'string', 'enum' => ['fast', 'deep']]]];

        self::assertSame(['id' => 'twelve'], ToolArguments::fitted(['id' => 'twelve'], $schema));
        self::assertSame('the argument "id" must be of type integer', ToolArguments::problem(['id' => 'twelve'], $schema));
        self::assertSame('the argument "ids" must be of type array', ToolArguments::problem(['ids' => ['a']], $schema));
        self::assertSame('the argument "mode" must be one of: fast, deep', ToolArguments::problem(['mode' => 'slow'], $schema));
        self::assertStringContainsString('holds a placeholder', (string) ToolArguments::problem(['ids' => ['${create_document.file_id}']], $schema));
        self::assertStringContainsString('holds a placeholder', (string) ToolArguments::problem(['id' => '{{file_id}}'], $schema));
    }

    public function testAnOpenSchemaTakesOtherNames(): void
    {
        self::assertNull(ToolArguments::problem(['anything' => 1], ['type' => 'object']));
        self::assertNull(ToolArguments::problem([], []));
    }

    public function testANameIsSaidBackWithoutMarkup(): void
    {
        self::assertSame('custom:ordertool_call', ToolArguments::label('custom:order<tool_call>'));
        self::assertSame(64, mb_strlen(ToolArguments::label(str_repeat('a', 200))));
    }
}
