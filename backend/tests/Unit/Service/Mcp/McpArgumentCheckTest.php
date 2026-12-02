<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Service\Mcp\McpArgumentCheck;
use PHPUnit\Framework\TestCase;

final class McpArgumentCheckTest extends TestCase
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'query' => ['type' => 'string'],
            'limit' => ['type' => 'integer'],
            'order' => ['type' => 'string', 'enum' => ['asc', 'desc']],
            'aggregations' => [
                'type' => ['null', 'array'],
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'field' => ['type' => 'string'],
                        'metric' => ['type' => 'string'],
                    ],
                    'required' => ['field'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'additionalProperties' => false,
    ];

    public function testArgumentsThatFitTheSchemaHaveNoProblem(): void
    {
        self::assertSame([], McpArgumentCheck::problems(
            ['query' => 'songs', 'limit' => 10, 'order' => 'desc', 'aggregations' => [['field' => 'audio.artist', 'metric' => 'sum']]],
            self::SCHEMA,
        ));
    }

    public function testAnInventedFieldIsNamedWithTheFieldsThereAre(): void
    {
        $problems = McpArgumentCheck::problems(['aggregations' => [['field' => 'audio.artist', 'fieldMetric' => 'sum']]], self::SCHEMA);

        self::assertSame([[
            'kind' => McpArgumentCheck::UNKNOWN_FIELD,
            'text' => 'aggregations[0].fieldMetric is not a field of aggregations[0], its fields are field, metric',
        ]], $problems);
    }

    public function testMissingWrongAndNotAllowedValuesAreNamed(): void
    {
        $problems = McpArgumentCheck::problems(['limit' => '10', 'order' => 'up', 'aggregations' => [['metric' => 'sum']]], self::SCHEMA);

        self::assertSame(
            [McpArgumentCheck::WRONG_TYPE, McpArgumentCheck::NOT_ALLOWED, McpArgumentCheck::MISSING_FIELD],
            array_column($problems, 'kind'),
        );
        self::assertSame('limit is a string, the schema wants integer', $problems[0]['text']);
        self::assertSame('order is "up", allowed are "asc", "desc"', $problems[1]['text']);
        self::assertSame('aggregations[0].field is missing', $problems[2]['text']);
    }

    public function testAFieldOutsideTheSchemaCountsOnlyWhereTheSchemaAllowsNoOthers(): void
    {
        $open = ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]];

        self::assertSame([], McpArgumentCheck::problems(['query' => 'x', 'page_size' => 5], $open));
    }

    public function testAFieldTheSchemaAllowsByItsNameIsNotUnknown(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['query' => ['type' => 'string']],
            'patternProperties' => ['^filter_[a-z]+$' => ['type' => 'string'], '(?<!unreadable' => ['type' => 'string']],
            'additionalProperties' => false,
        ];
        $strict = ['patternProperties' => ['^filter_[a-z]+$' => ['type' => 'string']]] + $schema;

        self::assertSame([], McpArgumentCheck::problems(['query' => 'x', 'filter_artist' => 'Seeed'], $strict));
        self::assertSame([[
            'kind' => McpArgumentCheck::UNKNOWN_FIELD,
            'text' => 'artist is not a field of the arguments, its fields are query, and names matching ^filter_[a-z]+$',
        ]], McpArgumentCheck::problems(['query' => 'x', 'artist' => 'Seeed'], $strict));
        self::assertSame([], McpArgumentCheck::problems(['query' => 'x', 'artist' => 'Seeed'], $schema), 'a pattern PHP cannot read may allow it');
    }

    public function testAFieldWithABooleanSchemaIsAField(): void
    {
        $schema = ['type' => 'object', 'properties' => ['query' => ['type' => 'string'], 'filter' => true], 'additionalProperties' => false];

        self::assertSame([], McpArgumentCheck::problems(['query' => 'x', 'filter' => ['artist' => 'Seeed']], $schema));
    }

    public function testAWholeNumberWrittenAsFloatIsAnInteger(): void
    {
        self::assertSame([], McpArgumentCheck::problems(['limit' => 20.0], self::SCHEMA));
        self::assertSame(McpArgumentCheck::WRONG_TYPE, McpArgumentCheck::problems(['limit' => 2.5], self::SCHEMA)[0]['kind']);
    }

    public function testACombinedSchemaIsNotChecked(): void
    {
        $schema = ['type' => 'object', 'properties' => ['target' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]]]];

        self::assertSame([], McpArgumentCheck::problems(['target' => ['id' => 1]], $schema));
    }

    public function testObjectsEncodedForTheWireAndEmptyObjectsAreObjects(): void
    {
        $object = new \stdClass();
        $object->field = 'audio.artist';
        $object->bogus = true;
        $schema = ['type' => 'object', 'properties' => [
            'filter' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind']],
            'aggregations' => self::SCHEMA['properties']['aggregations'],
        ]];

        $problems = McpArgumentCheck::problems(['filter' => [], 'aggregations' => [$object]], $schema);

        self::assertSame(['filter.kind is missing', 'aggregations[0].bogus is not a field of aggregations[0], its fields are field, metric'], array_column($problems, 'text'));
    }

    public function testTheListOfProblemsIsShort(): void
    {
        $arguments = [];
        for ($i = 0; $i < 20; ++$i) {
            $arguments['made_up_'.$i] = $i;
        }

        $problems = McpArgumentCheck::problems($arguments, self::SCHEMA);

        self::assertCount(8, $problems);
        self::assertSame("- {$problems[0]['text']}\n- {$problems[1]['text']}", McpArgumentCheck::describe(array_slice($problems, 0, 2)));
    }
}
