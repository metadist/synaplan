<?php

declare(strict_types=1);

namespace App\DTO;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FileListPage',
    description: 'One page of GET /api/v1/files.',
    required: ['success', 'files', 'shared', 'pagination'],
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'files', type: 'array', items: new OA\Items(ref: new Model(type: FileListItem::class))),
        new OA\Property(
            property: 'shared',
            type: 'object',
            nullable: true,
            description: 'Set when the page lists a folder shared with the caller (shared_folder).',
            required: ['resourceId', 'canEdit'],
            properties: [
                new OA\Property(property: 'resourceId', type: 'string', example: '7:Contracts'),
                new OA\Property(property: 'canEdit', type: 'boolean', example: false),
            ],
        ),
        new OA\Property(
            property: 'pagination',
            type: 'object',
            required: ['page', 'limit', 'total', 'pages'],
            properties: [
                new OA\Property(property: 'page', type: 'integer', example: 1),
                new OA\Property(property: 'limit', type: 'integer', example: 50),
                new OA\Property(property: 'total', type: 'integer', example: 3),
                new OA\Property(property: 'pages', type: 'integer', example: 1),
            ],
        ),
    ],
)]
final class FileListPage
{
}
