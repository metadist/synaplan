<?php

declare(strict_types=1);

namespace App\AI\StructuredOutput\Schema;

use App\AI\StructuredOutput\StructuredOutputSchema;

/**
 * JSON schema for the answer of the project board's extraction
 * ({@see \App\Service\Project\Board\ProjectBoardReply}).
 *
 * Every property is required and nullable: strict mode takes no omittable
 * key, and each kind of item uses only some of the fields.
 *
 * `again` is part of it only for an exchange that comes with the list of
 * what the person turned down: every other exchange is asked as before.
 */
final class ProjectBoardSchema
{
    private const TEXT = ['type' => ['string', 'null']];

    public static function build(bool $again = false): StructuredOutputSchema
    {
        $more = $again ? ['again' => ['type' => ['integer', 'null']]] : [];

        return new StructuredOutputSchema(
            name: 'project_board_extraction',
            schema: [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'op' => ['type' => 'string', 'enum' => ['add', 'update', 'done']],
                                'kind' => ['type' => 'string', 'enum' => ['task', 'date', 'decision', 'cost', 'note']],
                                'ref' => ['type' => ['integer', 'null']],
                                'said' => ['type' => 'string', 'enum' => ['stated', 'hedged', 'derived']],
                                'from' => ['type' => 'string', 'enum' => ['message', 'answer', 'file']],
                                'quote' => ['type' => 'string'],
                                'title' => self::TEXT,
                                'detail' => self::TEXT,
                                'due' => self::TEXT,
                                'start' => self::TEXT,
                                'end' => self::TEXT,
                                'repeat' => self::TEXT,
                                'contact' => self::TEXT,
                                'waiting' => ['type' => ['boolean', 'null']],
                                'amount' => ['type' => ['number', 'null']],
                                'estimated' => ['type' => ['boolean', 'null']],
                                'currency' => self::TEXT,
                                ...$more,
                            ],
                            'required' => ['op', 'kind', 'ref', 'said', 'from', 'quote', 'title', 'detail', 'due', 'start', 'end', 'repeat', 'contact', 'waiting', 'amount', 'estimated', 'currency', ...array_keys($more)],
                        ],
                    ],
                ],
                'required' => ['items'],
            ],
        );
    }
}
