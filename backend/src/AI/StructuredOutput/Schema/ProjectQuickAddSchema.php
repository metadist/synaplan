<?php

declare(strict_types=1);

namespace App\AI\StructuredOutput\Schema;

use App\AI\StructuredOutput\StructuredOutputSchema;
use App\Entity\ProjectItem;

/**
 * JSON schema for what a line typed on the Tasks or Calendar tab holds
 * ({@see \App\Service\Project\Board\ProjectQuickAdd}). Every property is
 * required and nullable: strict mode takes no omittable key.
 */
final class ProjectQuickAddSchema
{
    private const TEXT = ['type' => ['string', 'null']];

    /**
     * @param string $kind ProjectItem::KIND_TASK or ProjectItem::KIND_DATE
     */
    public static function build(string $kind): StructuredOutputSchema
    {
        $fields = ProjectItem::KIND_DATE === $kind
            ? ['start' => self::TEXT, 'end' => self::TEXT, 'repeat' => self::TEXT, 'contact' => self::TEXT]
            : ['due' => self::TEXT, 'contact' => self::TEXT, 'waiting' => ['type' => ['boolean', 'null']]];
        $properties = ['title' => ['type' => 'string'], ...$fields];

        return new StructuredOutputSchema(
            name: 'project_quick_add_'.$kind,
            schema: [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => $properties,
                            'required' => array_keys($properties),
                        ],
                    ],
                ],
                'required' => ['items'],
            ],
        );
    }
}
