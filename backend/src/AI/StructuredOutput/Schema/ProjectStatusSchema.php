<?php

declare(strict_types=1);

namespace App\AI\StructuredOutput\Schema;

use App\AI\StructuredOutput\StructuredOutputSchema;

/**
 * JSON schema for the written status of a project's board
 * ({@see \App\Service\Project\Status\ProjectStatusWriter}): one text.
 */
final class ProjectStatusSchema
{
    public static function build(): StructuredOutputSchema
    {
        return new StructuredOutputSchema(
            name: 'project_status',
            schema: [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => ['status' => ['type' => 'string']],
                'required' => ['status'],
            ],
        );
    }
}
