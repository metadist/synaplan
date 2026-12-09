<?php

declare(strict_types=1);

namespace App\DTO;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FileListItem',
    description: 'One file in GET /api/v1/files.',
    required: ['id', 'filename', 'path', 'file_type', 'file_size', 'mime', 'status', 'text_preview', 'uploaded_at', 'uploaded_date', 'message_id', 'group_key', 'group_label'],
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 42),
        new OA\Property(property: 'filename', type: 'string', example: 'offer-2026.pdf'),
        new OA\Property(property: 'display_name', type: 'string', description: 'Original (source) name when present, else the stored name.', example: 'Offer 2026.pdf'),
        new OA\Property(property: 'original_name', type: 'string', nullable: true, example: 'Offer 2026.pdf'),
        new OA\Property(property: 'path', type: 'string', example: '13/000/00013/2026/12/offer-2026.pdf'),
        new OA\Property(property: 'file_type', type: 'string', example: 'pdf'),
        new OA\Property(property: 'file_size', type: 'integer', example: 48213),
        new OA\Property(property: 'mime', type: 'string', example: 'application/pdf'),
        new OA\Property(property: 'status', type: 'string', example: 'vectorized'),
        new OA\Property(property: 'source', type: 'string', description: 'Where the file came from, e.g. upload, nextcloud, outlook, generated.', example: 'upload'),
        new OA\Property(property: 'origin_kind', type: 'string', nullable: true, description: 'image, video, audio, calendar, document or artefact.', example: 'document'),
        new OA\Property(property: 'incoming', type: 'boolean', example: false),
        new OA\Property(property: 'message_id', type: 'integer', nullable: true, example: null),
        new OA\Property(property: 'chat_id', type: 'integer', nullable: true, description: 'The chat the originating message belongs to.', example: null),
        new OA\Property(property: 'provider', type: 'string', nullable: true, example: null),
        new OA\Property(property: 'generated', type: 'boolean', example: false),
        new OA\Property(property: 'generated_model', type: 'string', nullable: true, example: null),
        new OA\Property(property: 'credentials', type: 'string', nullable: true, example: null),
        new OA\Property(property: 'thumb_url', type: 'string', nullable: true, example: '/api/v1/files/42/thumb'),
        new OA\Property(property: 'text_preview', type: 'string', description: 'The first 200 characters of the extract.', example: 'Dear Ms Weber, thank you for your request'),
        new OA\Property(property: 'extracted_text_length', type: 'integer', example: 5120),
        new OA\Property(property: 'error', type: 'string', nullable: true, description: 'Plain-language reason a failed file has no extract.', example: null),
        new OA\Property(property: 'uploaded_at', type: 'integer', description: 'Unix timestamp.', example: 1796760000),
        new OA\Property(property: 'uploaded_date', type: 'string', example: '2026-12-08 22:40:00'),
        new OA\Property(property: 'group_key', type: 'string', nullable: true, description: 'The knowledge folder key. Machine keys are TASKPROMPT:{topic}, TASKPROMPT:agent:{slug} and WIDGET:{widgetId}; show group_label instead of any key.', example: 'TASKPROMPT:w_3f9a1c2b7d4e5f'),
        new OA\Property(property: 'group_label', type: 'string', nullable: true, description: 'What the folder is called: the name a person gave it, or for a machine key its owner\'s name (the agent, the widget, or the topic\'s short description). Null when the file is in no folder or a machine key\'s owner is gone.', example: 'Support widget'),
        new OA\Property(property: 'chunks', type: 'integer', example: 12),
        new OA\Property(property: 'chunk_count', type: 'integer', example: 12),
        new OA\Property(property: 'vector_state', type: 'string', description: 'none, pending, vectorized, failed, not_applicable or stale.', example: 'vectorized'),
        new OA\Property(property: 'failure', type: 'string', nullable: true, description: 'Failure code, translated by the client.', example: null),
        new OA\Property(property: 'is_vectorized', type: 'boolean', example: true),
    ],
)]
final class FileListItem
{
}
