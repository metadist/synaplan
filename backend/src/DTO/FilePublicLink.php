<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

/**
 * The public link of one file, as the owner sees it.
 */
#[OA\Schema(
    schema: 'FilePublicLink',
    required: ['is_public', 'share_url', 'share_token', 'expires_at', 'is_expired'],
    properties: [
        new OA\Property(property: 'is_public', type: 'boolean', example: true, description: 'The file has a public link'),
        new OA\Property(property: 'share_url', type: 'string', nullable: true, example: '/api/v1/public/files/3f2a…', description: 'Path of the link on the origin that serves the API'),
        new OA\Property(property: 'share_token', type: 'string', nullable: true, example: '3f2a…'),
        new OA\Property(property: 'expires_at', type: 'integer', nullable: true, example: 1767225600, description: 'Unix seconds; null for no end'),
        new OA\Property(property: 'is_expired', type: 'boolean', example: false),
        new OA\Property(property: 'share_blocked', type: 'boolean', example: false, description: 'Only on GET: the file was removed from sharing after a content report and cannot get a link'),
    ],
    type: 'object'
)]
final class FilePublicLink
{
}
