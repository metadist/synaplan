<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Office\NewOfficeDocument;
use App\Service\Office\NewOfficeDocumentRefused;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Makes an empty office file in the library, for the office editor to open.
 */
#[OA\Tag(name: 'Files')]
final class OfficeDocumentController extends AbstractController
{
    public function __construct(private readonly NewOfficeDocument $documents)
    {
    }

    #[Route('/api/v1/files/office-documents', name: 'api_files_office_document_new', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/office-documents',
        operationId: 'fileNewOfficeDocument',
        summary: 'Make an empty office document',
        description: 'Stores an empty Word, Excel or PowerPoint file in the library of the signed-in person. Open it with the edit session of its id. The storage quota applies as for an upload. Answers 404 when the office editor is not configured.',
        tags: ['Files'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['kind', 'name'], properties: [
            new OA\Property(property: 'kind', type: 'string', enum: ['docx', 'xlsx', 'pptx'], example: 'docx'),
            new OA\Property(property: 'name', type: 'string', maxLength: NewOfficeDocument::MAX_NAME_LENGTH, example: 'Offer for the kitchen', description: 'The name without its ending. Characters a file name cannot carry become a blank.'),
            new OA\Property(property: 'group_key', type: 'string', nullable: true, maxLength: NewOfficeDocument::MAX_FOLDER_LENGTH, example: 'Contracts', description: 'The folder of the library. Left out: no folder.'),
        ])),
        responses: [
            new OA\Response(response: 201, description: 'The new file', content: new OA\JsonContent(
                required: ['id', 'filename', 'file_type', 'file_size'],
                properties: [
                    new OA\Property(property: 'id', type: 'integer', example: 812),
                    new OA\Property(property: 'filename', type: 'string', example: 'Offer for the kitchen.docx'),
                    new OA\Property(property: 'file_type', type: 'string', example: 'docx'),
                    new OA\Property(property: 'file_size', type: 'integer', description: 'Bytes', example: 6240),
                ],
                type: 'object',
            )),
            new OA\Response(response: 400, description: 'Unknown kind, no name, a name or folder that is too long, or a project\'s folder'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'The office editor is not configured'),
            new OA\Response(response: 422, description: 'The library did not take the file; `code` says why (storage_full, type_refused)'),
        ],
    )]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->json(['error' => 'The request body must be a JSON object'], Response::HTTP_BAD_REQUEST);
        }
        $kind = $data['kind'] ?? null;
        $name = $data['name'] ?? null;
        $folder = $data['group_key'] ?? null;
        if (!\is_string($kind) || !\is_string($name) || (null !== $folder && !\is_string($folder))) {
            return $this->json(['error' => 'kind and name must be strings, group_key a string or left out'], Response::HTTP_BAD_REQUEST);
        }

        try {
            return $this->json($this->documents->create($user, $kind, $name, $folder), Response::HTTP_CREATED);
        } catch (NewOfficeDocumentRefused $e) {
            $body = null === $e->refusal ? ['error' => $e->getMessage()] : ['error' => $e->getMessage(), 'code' => $e->refusal];

            return $this->json($body, $e->status);
        }
    }
}
