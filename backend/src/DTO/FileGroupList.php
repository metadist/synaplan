<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FileGroupList',
    description: 'GET /api/v1/files/groups: the knowledge folders, sorted by key.',
    required: ['success', 'groups'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(
            property: 'groups',
            type: 'array',
            items: new OA\Items(
                required: ['name', 'label', 'count'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', description: 'The folder key. Pass it back as group_key; show label.', example: 'TASKPROMPT:w_3f9a1c2b7d4e5f'),
                    new OA\Property(property: 'label', type: 'string', nullable: true, description: 'What the folder is called: the name a person gave it, or for a machine key its owner\'s name. Null when a machine key\'s owner is gone.', example: 'Support widget'),
                    new OA\Property(property: 'count', type: 'integer', example: 4),
                ],
            ),
        ),
    ],
)]
final class FileGroupList
{
}
