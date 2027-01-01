<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\OpenApi\File\FileReadingAnswer;
use App\Attribute\OpenApi\File\FileReadingRefused;
use App\Attribute\OpenApi\File\UploadedFilesResponse;
use App\DTO\FileGroupList;
use App\DTO\FileListPage;
use App\Entity\File;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\FileRepository;
use App\Repository\MessageRepository;
use App\Repository\ModelRepository;
use App\Repository\WidgetSessionRepository;
use App\Service\Document\DocumentKind;
use App\Service\Document\DocumentOfficeMergeService;
use App\Service\Document\Persist\DocumentReplacedException;
use App\Service\Document\Persist\DocumentRevisionService;
use App\Service\File\DocumentGeneratorService;
use App\Service\File\DocumentImageReferenceResolver;
use App\Service\File\FileGroupDeletionService;
use App\Service\File\FileHelper;
use App\Service\File\FileListingQuery;
use App\Service\File\FileListService;
use App\Service\File\FileStorageService;
use App\Service\File\FileUploadService;
use App\Service\File\InvalidProcessModelHintException;
use App\Service\File\Office\DocumentCombineException;
use App\Service\File\Office\DocumentCombineService;
use App\Service\File\Office\DocumentExportService;
use App\Service\File\Office\DocumentThumbnailGenerator;
use App\Service\File\Office\OfficeConverterClient;
use App\Service\File\ProcessModelHints;
use App\Service\File\SourceStaleCheck;
use App\Service\File\UploadOptions;
use App\Service\Iam\KnowledgeFolderShareCleanup;
use App\Service\Iam\ResourceKind\KnowledgeFolderKind;
use App\Service\Iam\SharedFileAccess;
use App\Service\Media\MediaAccessTokenService;
use App\Service\Moderation\MessageShareBlock;
use App\Service\RAG\VectorStorage\VectorMigrationService;
use App\Service\RAG\VectorStorage\VectorStorageFacade;
use App\Service\RateLimitService;
use App\Service\Usage\StorageQuotaService;
use App\Service\Widget\WidgetService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/files', name: 'api_files_')]
#[OA\Tag(name: 'Files')]
class FileController extends AbstractController
{
    public function __construct(
        private FileUploadService $uploadService,
        private FileListService $fileListService,
        private FileGroupDeletionService $fileGroupDeletionService,
        private FileStorageService $storageService,
        private StorageQuotaService $storageQuotaService,
        private RateLimitService $rateLimitService,
        private FileRepository $fileRepository,
        private MessageRepository $messageRepository,
        private WidgetSessionRepository $widgetSessionRepository,
        private WidgetService $widgetService,
        private VectorStorageFacade $vectorStorageFacade,
        private VectorMigrationService $migrationService,
        private DocumentGeneratorService $documentGenerator,
        private DocumentImageReferenceResolver $documentImageReferenceResolver,
        private MediaAccessTokenService $mediaAccessTokenService,
        private LoggerInterface $logger,
        private string $uploadDir,
        private DocumentExportService $documentExportService,
        private OfficeConverterClient $officeConverter,
        private DocumentCombineService $documentCombineService,
        private DocumentRevisionService $documentRevisionService,
        private DocumentOfficeMergeService $documentOfficeMergeService,
        private SharedFileAccess $sharedFileAccess,
        private KnowledgeFolderShareCleanup $folderShareCleanup,
        private ModelRepository $modelRepository,
    ) {
    }

    /**
     * Mint a short-lived, read-only credential for loading the caller's media.
     *
     * MOBILE-APP SEAM (Epic 7): media elements cannot send an `Authorization`
     * header, and the native shell has no cookie because it runs cross-origin
     * on `capacitor://localhost`. Clients attach this token to media URLs
     * instead of the session access token, so a URL that leaks cannot be used
     * for anything but reading media that user may read, and only briefly.
     */
    #[Route('/media-token', name: 'media_token', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/media-token',
        summary: 'Issue a short-lived read-only token for loading media URLs',
        tags: ['Files'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Media access token',
                content: new OA\JsonContent(
                    required: ['token', 'expiresIn'],
                    properties: [
                        new OA\Property(property: 'token', type: 'string', description: 'Attach as the media_token query parameter', example: 'eyJ1aWQiOjF9.9f86d0818...'),
                        new OA\Property(property: 'expiresIn', type: 'integer', description: 'Lifetime in seconds', example: 1800),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function mediaToken(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json([
            'token' => $this->mediaAccessTokenService->generate($user),
            'expiresIn' => MediaAccessTokenService::TTL,
        ]);
    }

    #[Route('/combine', name: 'combine', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/combine',
        summary: 'Combine office documents and PDFs into one PDF',
        description: 'Exports each input to PDF (when needed) and merges them with pdfunite. PDF-only sets work without the office engine; mixed office sets answer 503 when the engine is off.',
        tags: ['Files'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['fileIds'],
                properties: [
                    new OA\Property(property: 'fileIds', type: 'array', items: new OA\Items(type: 'integer'), example: [12, 15, 18]),
                    new OA\Property(property: 'filename', type: 'string', example: 'pack.pdf'),
                    new OA\Property(property: 'format', type: 'string', enum: ['pdf', 'docx', 'xlsx', 'pptx'], example: 'pdf'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Combined PDF created',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', example: 99),
                        new OA\Property(property: 'filename', type: 'string', example: 'pack.pdf'),
                        new OA\Property(property: 'file_type', type: 'string', example: 'pdf'),
                        new OA\Property(property: 'file_size', type: 'integer', example: 24576),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid selection'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'One or more files were not found'),
            new OA\Response(response: 503, description: 'Office engine required for mixed office inputs'),
        ]
    )]
    public function combineFiles(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $payload = $request->toArray();
        $fileIds = $payload['fileIds'] ?? $payload['file_ids'] ?? [];
        if (!is_array($fileIds)) {
            return $this->json(['error' => 'fileIds must be an array'], Response::HTTP_BAD_REQUEST);
        }

        $filename = $payload['filename'] ?? null;
        $filename = is_string($filename) ? $filename : null;
        $format = strtolower(is_string($payload['format'] ?? null) ? $payload['format'] : 'pdf');

        try {
            if ('pdf' === $format) {
                $file = $this->documentCombineService->combineToPdf($user, $fileIds, $filename);
            } elseif (DocumentKind::isKnown($format)) {
                $file = $this->documentOfficeMergeService->combine($user, $fileIds, $format, $filename);
            } else {
                return $this->json(['error' => 'Unsupported combine format', 'reason' => 'unsupported'], Response::HTTP_BAD_REQUEST);
            }
        } catch (DocumentCombineException $e) {
            return $this->json(['error' => $e->getMessage(), 'reason' => $e->reason], $e->getCode());
        }

        return $this->json([
            'id' => $file->getId(),
            'filename' => $file->getFileName(),
            'file_type' => $file->getFileType(),
            'file_size' => $file->getFileSize(),
        ], Response::HTTP_CREATED);
    }

    #[Route('/upload', name: 'upload', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/upload',
        summary: 'Upload file(s) with flexible processing pipeline',
        tags: ['Files'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(property: 'files[]', type: 'array', items: new OA\Items(type: 'string', format: 'binary')),
                        new OA\Property(property: 'group_key', type: 'string', example: 'customer-support', description: 'Knowledge folder. An upload from nextcloud, opencloud or owncloud that names a folder other than DEFAULT skips the Incoming inbox; without one it lands there.'),
                        new OA\Property(property: 'process_level', type: 'string', enum: ['store', 'extract', 'vectorize', 'full'], example: 'vectorize'),
                        new OA\Property(property: 'source', type: 'string', enum: ['web_upload', 'chat_attachment', 'outlook', 'nextcloud', 'opencloud', 'owncloud', 'whatsapp', 'telegram', 'widget', 'api', 'notion'], example: 'nextcloud', description: 'Origin of the file (provenance). Defaults to web_upload. Integrations (Nextcloud/OpenCloud/ownCloud.online/Outlook) should set this so the file is labelled by source.'),
                        new OA\Property(property: 'original_name', type: 'string', example: '/Shared/Q3 Report.pdf', description: 'The file name at the source, preserved even when the stored name is normalised. Falls back to the uploaded filename.'),
                        new OA\Property(property: 'source_id', type: 'string', example: '12345', description: 'Stable external id of the file at its source (e.g. the Nextcloud file id). Enables overwrite-in-place and bulk stale checks. Sent with a single file per request.'),
                        new OA\Property(property: 'source_etag', type: 'string', example: 'a1b2c3', description: 'External version/etag captured at ingest; a differing value reported later marks the knowledge copy stale.'),
                        new OA\Property(property: 'overwrite', type: 'boolean', example: true, description: 'Replace the existing file matching (source, source_id) — or (group_key, original_name) — in place instead of creating a duplicate. Keeps the file id stable.'),
                        new OA\Property(property: 'retain_source', type: 'boolean', example: true, description: 'When false, the stored binary is discarded after successful vectorization; the row, extracted text and vectors are kept. Defaults to true.'),
                        new OA\Property(property: 'vectorize_model', type: 'string', example: 'ollama:bge-m3:vectorize', description: 'Optional catalog key for this file\'s embedding model. Omitted uses the account VECTORIZE default. Ignored on DESKTOP: knowledge folders so index and search stay on the same model. Unknown or non-VECTORIZE keys return 400.'),
                        new OA\Property(property: 'analyze_model', type: 'string', example: 'anthropic:claude-sonnet-4:chat', description: 'Optional ANALYZE catalog key. Unknown or non-ANALYZE keys return 400. The extract+vectorize pipeline does not run document analysis, so this value is not applied for process_level=vectorize.'),
                    ]
                )
            )
        ),
        responses: [
            new UploadedFilesResponse(200, 'All files uploaded successfully'),
            new UploadedFilesResponse(206, 'Some files, or all of them, were refused; `errors` says why'),
            new OA\Response(response: 400, description: 'No files provided, an unknown / wrong-capability model hint, or a project\'s folder as group_key'),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function uploadFiles(Request $request, #[CurrentUser] ?User $user, \App\Service\PlatformLink\SourceInstanceResolver $instances, \App\Service\CloudWatch\CloudFileUploads $uploads): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $groupKey = $request->request->get('group_key') ?: null;
        $processLevel = $request->request->get('process_level', 'vectorize');
        if (!in_array($processLevel, ['store', 'extract', 'vectorize', 'full'], true)) {
            $processLevel = 'vectorize';
        }

        // Provenance (03_file-management.md §3.1): integrations declare where the
        // file came from + its original name. Web uploads omit these → web_upload.
        $source = UploadOptions::normalizeSource((string) $request->request->get('source', 'web_upload'));
        $originalName = $request->request->get('original_name');
        $originalName = is_string($originalName) && '' !== trim($originalName) ? trim($originalName) : null;

        // Knowledge-file lifecycle (CORE-4): external identity + sync knobs an
        // integration passes so the same source file overwrites in place instead
        // of duplicating, and the binary can be dropped after embedding.
        $sourceId = $request->request->get('source_id');
        $sourceId = is_string($sourceId) && '' !== trim($sourceId) ? trim($sourceId) : null;
        $sourceEtag = $request->request->get('source_etag');
        $sourceEtag = is_string($sourceEtag) && '' !== trim($sourceEtag) ? trim($sourceEtag) : null;
        $overwrite = $request->request->getBoolean('overwrite');
        $retainSource = !$request->request->has('retain_source') || $request->request->getBoolean('retain_source');

        $hints = $this->reservedFolder(is_string($groupKey) ? $groupKey : null) ?? $this->processModelHints($request);
        if ($hints instanceof JsonResponse) {
            return $hints;
        }

        $options = new UploadOptions($source, $originalName, $sourceId, $sourceEtag, $overwrite, $retainSource, $hints->vectorizeModelId, $instances->fromRequest($request), $request->request->has('keep_synced') ? $request->request->getBoolean('keep_synced') : null);

        $uploadedFiles = $request->files->get('files', []);

        // Silent-truncation guard. PHP's `max_file_uploads` (default 20) drops
        // any files past the limit from `$_FILES` without raising an error,
        // and there is no signal in $_FILES that this happened. The
        // file-manager / RAG UI lets users select hundreds of files, so the
        // 21st…Nth file would simply vanish — exactly the silent failure the
        // customer hit ("selected 50, only 20 uploaded, no error"). We now
        // require the client to send the intended count as `file_count` and
        // return 413 the moment PHP saw fewer files than declared, with the
        // active server ceiling so the UI can chunk and retry.
        $declaredCount = $request->request->getInt('file_count', 0);
        $actualCount = is_array($uploadedFiles) ? count($uploadedFiles) : ($uploadedFiles ? 1 : 0);
        $maxFileUploads = self::getMaxFileUploads();

        if ($declaredCount > 0 && $declaredCount > $actualCount) {
            return $this->json([
                'error' => sprintf(
                    'Server accepted %d of %d files in this request (PHP max_file_uploads = %d). Retry with smaller batches.',
                    $actualCount,
                    $declaredCount,
                    $maxFileUploads,
                ),
                'reason' => 'max_file_uploads_exceeded',
                'received' => $actualCount,
                'declared' => $declaredCount,
                'max_files_per_request' => $maxFileUploads,
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        if (empty($uploadedFiles)) {
            return $this->json(['error' => 'No files uploaded. Use form-data with files[] field'], Response::HTTP_BAD_REQUEST);
        }

        $result = $uploads->upload($uploadedFiles, $user, $groupKey, $processLevel, $options);

        return $this->json($result, $result['success'] ? Response::HTTP_OK : Response::HTTP_PARTIAL_CONTENT);
    }

    /**
     * Resolve PHP's effective `max_file_uploads` runtime limit.
     *
     * Returned to the client via the pre-flight check so the UI can chunk
     * large selections into safe batches. Defensive against a misreported
     * INI (some hosters return '' for unset values) — fall back to PHP's
     * historical default of 20 in that case.
     */
    private static function getMaxFileUploads(): int
    {
        $raw = ini_get('max_file_uploads');
        if (false === $raw || '' === $raw) {
            return 20;
        }
        $value = (int) $raw;

        return $value > 0 ? $value : 20;
    }

    #[Route('/check-upload', name: 'check_upload', methods: ['POST'], priority: 10)]
    #[OA\Post(
        path: '/api/v1/files/check-upload',
        summary: 'Pre-flight check for an upload (quota, size, extension, rate limit)',
        description: 'Lightweight metadata-only check that lets the UI fail fast BEFORE streaming the file body. Prevents timeouts when an upload would be rejected for quota reasons.',
        tags: ['Files'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['filename', 'size'],
                properties: [
                    new OA\Property(property: 'filename', type: 'string', example: 'document.pdf'),
                    new OA\Property(property: 'size', type: 'integer', example: 1048576, description: 'File size in bytes'),
                    new OA\Property(property: 'mime', type: 'string', example: 'application/pdf', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Pre-flight result. allowed=false includes a reason and message; allowed=true means the upload may proceed.',
                content: new OA\JsonContent(
                    required: ['allowed', 'max_file_size', 'allowed_extensions', 'remaining'],
                    properties: [
                        new OA\Property(property: 'allowed', type: 'boolean', example: false),
                        new OA\Property(property: 'reason', type: 'string', enum: ['rate_limit_exceeded', 'file_too_large', 'file_empty', 'extension_not_allowed', 'storage_exceeded'], nullable: true),
                        new OA\Property(property: 'code', type: 'string', enum: ['rate_limited', 'too_large', 'empty', 'type_refused', 'storage_full'], description: 'The reason as the upload itself names it; only with allowed=false'),
                        new OA\Property(property: 'resetAt', type: 'integer', description: 'Only with `rate_limited`: Unix time at which the next file may be read. Missing when the limit never frees again by itself', example: 1767225600),
                        new OA\Property(property: 'message', type: 'string', nullable: true),
                        new OA\Property(property: 'max_file_size', type: 'integer', description: 'Per-file size limit in bytes'),
                        new OA\Property(
                            property: 'allowed_extensions',
                            type: 'array',
                            items: new OA\Items(type: 'string'),
                        ),
                        new OA\Property(property: 'remaining', type: 'integer', description: 'Remaining storage quota in bytes'),
                        new OA\Property(property: 'used', type: 'integer', nullable: true),
                        new OA\Property(property: 'limit', type: 'integer', nullable: true),
                        new OA\Property(property: 'max_files_per_request', type: 'integer', description: 'Max files per multipart POST (PHP max_file_uploads). UI must batch above this.'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid input'),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function checkUpload(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode((string) $request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        $filename = isset($data['filename']) ? trim((string) $data['filename']) : '';
        if ('' === $filename) {
            return $this->json(['error' => 'filename is required'], Response::HTTP_BAD_REQUEST);
        }

        if (!isset($data['size']) || !is_numeric($data['size'])) {
            return $this->json(['error' => 'size (integer, bytes) is required'], Response::HTTP_BAD_REQUEST);
        }
        $size = (int) $data['size'];
        if ($size < 0) {
            return $this->json(['error' => 'size must be a non-negative integer'], Response::HTTP_BAD_REQUEST);
        }

        $result = $this->uploadService->checkUpload($user, $filename, $size);
        // Surface PHP's runtime cap so the UI can chunk bulk selections
        // BEFORE building the multipart body. Without this, the only signal
        // is the 413 from the upload itself — which the user only sees AFTER
        // streaming the request.
        $result['max_files_per_request'] = self::getMaxFileUploads();

        return $this->json($result);
    }

    #[Route('/{id}/process', name: 'process', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/process',
        summary: 'Trigger extraction and vectorization for a stored file',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(properties: [
                new OA\Property(property: 'vectorize_model', type: 'string', example: 'ollama:bge-m3:vectorize', description: 'Optional VECTORIZE catalog key. Ignored when the file lives in a DESKTOP: folder (index uses the workspace search default).'),
                new OA\Property(property: 'analyze_model', type: 'string', example: 'anthropic:claude-sonnet-4:chat', description: 'Validated as an ANALYZE catalog key (400 if unknown). Not applied on extract+vectorize.'),
            ])
        ),
        responses: [
            new OA\Response(response: 200, description: 'Processing result', content: new OA\JsonContent(
                required: ['success', 'status'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: false),
                    new OA\Property(property: 'status', type: 'string', example: 'uploaded'),
                    new OA\Property(property: 'error', type: 'string', example: 'Rate limit exceeded for FILE_ANALYSIS. Used: 10/10'),
                    new OA\Property(property: 'code', type: 'string', description: '`rate_limited` when the limit for reading files is used up, else why the file failed (the `failure` of the file in the list)', example: 'rate_limited'),
                    new OA\Property(property: 'resetAt', type: 'integer', description: 'Only with `rate_limited`: Unix time at which the next file may be read. Missing when the limit never frees again by itself', example: 1767225600),
                ],
            )),
            new OA\Response(response: 400, description: 'Unknown or wrong-capability model hint'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function processFile(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        if (in_array($file->getStatus(), ['vectorized', 'processed'], true)) {
            return $this->json(['success' => true, 'status' => $file->getStatus(), 'already_processed' => true]);
        }

        $hints = $this->processModelHints($request);
        if ($hints instanceof JsonResponse) {
            return $hints;
        }

        $result = $this->uploadService->processFile($file, $user, $hints);

        return $this->json($result);
    }

    #[Route('/{id}/describe', name: 'describe', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/describe',
        summary: 'Describe, vectorize & sort a file (makes images/audio/video RAG-ready)',
        description: 'Generates a RAG-ready description (rich scene description for images, transcript + visual for audio/video, text for documents), vectorizes it, and files the result into an AI-chosen knowledge group when the user has not already chosen one.',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new FileReadingAnswer('File described and vectorized'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found or missing on disk'),
            new OA\Response(response: 409, description: 'The file is still being read (code `already_reading`)'),
            new OA\Response(response: 422, description: 'No searchable content could be derived'),
            new FileReadingRefused('The limit for reading files is used up (code `rate_limited`); the file stays as it was'),
            new OA\Response(response: 500, description: 'Description or vectorization failed'),
        ]
    )]
    public function describeFile(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $result = $this->uploadService->describeVectorizeAndSort($file, $user);

        if ($result['success']) {
            return $this->json($result);
        }

        return $this->json($result, self::readingStatus($result['errorType'] ?? null));
    }

    #[Route('/{id}/index-prompt', name: 'index_prompt', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/index-prompt',
        summary: 'Add an AI-generated file to the knowledge base (AI description)',
        description: 'Vectorizes an AI DESCRIPTION of the generated artefact so it becomes searchable by its actual content (#1224). The stored generation prompt is only a fallback when no description can be derived. An optional group_key files the content into that knowledge group instead of the AI-suggested one.',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [new OA\Property(property: 'group_key', type: 'string', nullable: true, example: 'Marketing')]
            )
        ),
        responses: [
            new FileReadingAnswer('File indexed'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
            new OA\Response(response: 409, description: 'The file is still being read (code `already_reading`)'),
            new OA\Response(response: 422, description: 'No searchable content available'),
            new FileReadingRefused('The limit for reading files is used up (code `rate_limited`); nothing was indexed'),
            new OA\Response(response: 500, description: 'Vectorization failed'),
        ]
    )]
    public function indexPrompt(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        // Optional target knowledge group: both indexing paths below keep a
        // user-chosen group (they only auto-suggest when none is set), so
        // setting it on the file up front routes the vectors there.
        $body = '' !== $request->getContent() ? $request->toArray() : [];
        $requestedGroup = isset($body['group_key']) && is_string($body['group_key']) ? trim($body['group_key']) : '';
        if ('' !== $requestedGroup && 'DEFAULT' !== $requestedGroup && !Project::isGroupKey($requestedGroup) && !$this->inProject($file)) {
            $file->setGroupKey($requestedGroup);
        }

        // #1224: the searchable content must be the AI DESCRIPTION of the
        // artefact, not the technical generation prompt — the prompt describes
        // the wish, the description describes the actual content, and only the
        // latter makes the file findable by what is visible/audible in it.
        // describeVectorizeAndSort() derives that description from the real
        // file (vision for images, transcript for audio/video, text for
        // documents), so it is the primary path for EVERY generated artefact.
        $result = $this->uploadService->describeVectorizeAndSort($file, $user);

        // Degraded fallback: when no description can be derived (vision model
        // unavailable, undecodable file), fall back to the stored generation
        // prompt so the action still yields a searchable entry.
        if (!$result['success'] && !in_array($result['errorType'] ?? null, ['rate_limited', 'already_reading'], true)) {
            $prompt = $this->resolveGenerationPrompt($file);
            if ('' !== trim($prompt)) {
                $result = $this->uploadService->indexGenerationPrompt($file, $user, $prompt);
            }
        }

        if ($result['success']) {
            return $this->json($result);
        }

        return $this->json($result, self::readingStatus($result['errorType'] ?? null));
    }

    /**
     * The stored generation prompt of an AI-generated file: the resolved media
     * prompt (BMESSAGEMETA.media_prompt) if present, else the originating
     * message text. Fallback content only (#1224).
     */
    private function resolveGenerationPrompt(File $file): string
    {
        $messageId = $file->getMessageId();
        if (null === $messageId) {
            return '';
        }

        $message = $this->messageRepository->find($messageId);
        if (!$message) {
            return '';
        }

        $prompt = (string) ($message->getMeta('media_prompt') ?? '');

        return '' !== trim($prompt) ? $prompt : $message->getText();
    }

    #[Route('/{id}/download', name: 'download', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/download',
        summary: 'Download a file',
        tags: ['Files'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: MediaAccessTokenService::QUERY_PARAM, in: 'query', required: false, description: 'Read-only media token from /api/v1/files/media-token, for clients that cannot send an Authorization header', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'File content'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function downloadFile(int $id, Request $request, #[CurrentUser] ?User $user): Response
    {
        // An <img>/<video> pointing at this route carries a media token in the
        // URL instead of a header; it grants nothing but reading the files
        // this user may read (see MediaAccessTokenService).
        $user ??= $this->mediaAccessTokenService->resolveUser($request);

        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file) {
            if ($this->sharedFileAccess->isMissingReferencedFile($user, $id)) {
                return $this->json(['error' => 'iam.fileUnavailable'], Response::HTTP_GONE);
            }

            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->isFileAccessibleByUser($file, $user)) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $absolutePath = $this->uploadDir.'/'.$file->getFilePath();
        if (!FileHelper::fileExistsNfs($absolutePath)) {
            // Issue #1190: a chat-generated file can lose its on-disk binary
            // (e.g. a Docker rebuild) while BFILETEXT — the Markdown/text source
            // it was built from — survives in the DB. Rather than a dead-end 404
            // (the user can still preview the content), regenerate the binary
            // from BFILETEXT on the fly so the download stays consistent with
            // the preview.
            $regenerated = $this->regenerateMissingBinary($file);
            if (null !== $regenerated) {
                return $regenerated;
            }

            return $this->json(['error' => 'File not found on disk'], Response::HTTP_NOT_FOUND);
        }

        $response = new BinaryFileResponse($absolutePath);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->getFileName());
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-cache, must-revalidate');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    #[Route('/{id}/export', name: 'export', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/export',
        summary: 'Export a file to another format (PDF)',
        description: 'Converts an office document to PDF via Collabora CODE. An already-PDF file is returned as-is. Answers 503 when the office engine is disabled and the source is not a PDF.',
        tags: ['Files'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'format', in: 'query', required: true, schema: new OA\Schema(type: 'string', enum: ['pdf'], example: 'pdf')),
            new OA\Parameter(name: 'inline', in: 'query', required: false, description: 'Set to 1 to send Content-Disposition: inline (preview)', schema: new OA\Schema(type: 'integer', enum: [0, 1])),
            new OA\Parameter(name: MediaAccessTokenService::QUERY_PARAM, in: 'query', required: false, description: 'Read-only media token from /api/v1/files/media-token, for clients that cannot send an Authorization header', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'File content'),
            new OA\Response(response: 400, description: 'Unsupported format'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
            new OA\Response(response: 503, description: 'Office conversion is not configured'),
        ]
    )]
    public function exportFile(int $id, Request $request, #[CurrentUser] ?User $user): Response
    {
        $user ??= $this->mediaAccessTokenService->resolveUser($request);
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $file = $this->fileRepository->find($id);
        if (!$file) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->isFileAccessibleByUser($file, $user)) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        if ('pdf' !== strtolower((string) $request->query->get('format', ''))) {
            return $this->json(['error' => 'Unsupported export format'], Response::HTTP_BAD_REQUEST);
        }

        return $this->streamExportedPdf($file, '1' === (string) $request->query->get('inline'));
    }

    #[Route('/{id}/revisions', name: 'revisions', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/revisions',
        summary: 'List structured document versions',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Revision list',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'revisions',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'version', type: 'integer', example: 2),
                                    new OA\Property(property: 'summary', type: 'string', example: 'Formatted column D'),
                                    new OA\Property(property: 'source', type: 'string', example: 'model'),
                                    new OA\Property(property: 'created', type: 'integer', example: 1756828800),
                                ]
                            )
                        ),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function listRevisions(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        $rows = [];
        foreach ($this->documentRevisionService->listFor($file) as $revision) {
            $rows[] = [
                'version' => $revision->getVersion(),
                'summary' => $revision->getSummary(),
                'source' => $revision->getSource(), 'created' => $revision->getCreated(),
            ];
        }

        return $this->json(['revisions' => $rows]);
    }

    #[Route('/{id}/revisions/{version}/restore', name: 'revisions_restore', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/revisions/{version}/restore',
        summary: 'Restore a previous structured document version',
        tags: ['Files'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'version', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Version restored'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File or version not found'),
            new OA\Response(response: 409, description: 'The file was replaced meanwhile; nothing was restored'),
        ]
    )]
    public function restoreRevision(int $id, int $version, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        try {
            if (null === $this->documentRevisionService->restore($file, $version)) {
                return $this->json(['error' => 'Version not found'], Response::HTTP_NOT_FOUND);
            }
        } catch (DocumentReplacedException) {
            return $this->json(['error' => 'The file was replaced meanwhile. Nothing was restored.'], Response::HTTP_CONFLICT);
        }

        return $this->json(['id' => $file->getId(), 'filename' => $file->getFileName(), 'file_size' => $file->getFileSize()]);
    }

    #[Route('/{id}/thumb', name: 'thumb', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/thumb',
        summary: 'Serve a file thumbnail (e.g. a video poster frame)',
        description: 'Returns the generated thumbnail image for a file (video poster frames from ThumbnailService, plus office/PDF first-page posters from DocumentThumbnailGenerator). Responds 404 when the file has no thumbnail, letting the client fall back to a type icon.',
        tags: ['Files'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: MediaAccessTokenService::QUERY_PARAM, in: 'query', required: false, description: 'Read-only media token from /api/v1/files/media-token, for clients that cannot send an Authorization header', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Thumbnail image'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File or thumbnail not found'),
        ]
    )]
    public function thumbnail(int $id, Request $request, #[CurrentUser] ?User $user): Response
    {
        // Same read-only media-token path as downloadFile(): an <img> poster
        // carries the token in the URL because it cannot send an auth header.
        $user ??= $this->mediaAccessTokenService->resolveUser($request);

        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file) {
            if ($this->sharedFileAccess->isMissingReferencedFile($user, $id)) {
                return $this->json(['error' => 'iam.fileUnavailable'], Response::HTTP_GONE);
            }

            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->isFileAccessibleByUser($file, $user)) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $thumbPath = $file->getThumbPath();
        if (null === $thumbPath || '' === $thumbPath) {
            return $this->json(['error' => 'No thumbnail'], Response::HTTP_NOT_FOUND);
        }

        $absolutePath = $this->uploadDir.'/'.ltrim($thumbPath, '/');
        if (!FileHelper::fileExistsNfs($absolutePath)) {
            return $this->json(['error' => 'Thumbnail not found on disk'], Response::HTTP_NOT_FOUND);
        }

        $response = new BinaryFileResponse($absolutePath);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE);
        $response->setPrivate();
        // A poster frame is immutable for the life of the file, so it is safe to
        // cache briefly in the browser to avoid re-fetching on every grid render.
        $response->headers->set('Cache-Control', 'private, max-age=3600');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * Rebuild a missing on-disk binary from the file's stored text source
     * (BFILETEXT) and return it as a one-shot download. Used as a safety net
     * for chat-generated files whose binary was lost (issue #1190). Returns
     * null when the file cannot be regenerated (no text or write failure), so
     * the caller falls back to a 404.
     */
    private function regenerateMissingBinary(File $file): ?BinaryFileResponse
    {
        $text = $file->getFileText();
        if ('' === trim($text)) {
            return null;
        }

        $extension = strtolower(pathinfo($file->getFileName(), PATHINFO_EXTENSION))
            ?: strtolower($file->getFileType());
        if ('' === $extension) {
            return null;
        }

        try {
            $tmpPath = tempnam(sys_get_temp_dir(), 'regen_').'.'.$extension;
            $images = $this->documentImageReferenceResolver->resolvePersistent($text, $file->getUserId());
            $this->documentGenerator->write($text, $extension, $tmpPath, $images);
        } catch (\Throwable $e) {
            $this->logger->warning('FileController: failed to regenerate missing binary from BFILETEXT', [
                'file_id' => $file->getId(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $this->logger->info('FileController: regenerated missing binary from BFILETEXT for download', [
            'file_id' => $file->getId(),
            'extension' => $extension,
        ]);

        $response = new BinaryFileResponse($tmpPath);
        $response->deleteFileAfterSend(true);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->getFileName());

        return $response;
    }

    #[Route('/{id}/content', name: 'content', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/content',
        summary: 'Get file metadata and extracted text',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'File content and metadata'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function getFileContent(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file) {
            if ($this->sharedFileAccess->isMissingReferencedFile($user, $id)) {
                return $this->json(['error' => 'iam.fileUnavailable'], Response::HTTP_GONE);
            }

            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->isFileAccessibleByUser($file, $user)) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'id' => $file->getId(),
            'filename' => $file->getFileName(),
            'file_path' => $file->getFilePath(),
            'file_type' => $file->getFileType(),
            'file_size' => $file->getFileSize(),
            'mime' => $file->getFileMime(),
            'extracted_text' => $file->getFileText() ?? '',
            'status' => $file->getStatus(),
            'uploaded_at' => $file->getCreatedAt(),
            'uploaded_date' => date('Y-m-d H:i:s', $file->getCreatedAt()),
        ]);
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files',
        summary: 'List uploaded files with pagination and search',
        tags: ['Files'],
        parameters: [
            new OA\Parameter(name: 'group_key', in: 'query', required: false, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'shared_folder', in: 'query', required: false, description: 'Knowledge-folder resource id (ownerId:groupKey) shared with the caller. Lists that folder instead of the caller\'s own files.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'search', in: 'query', required: false, description: 'Search in file name and content', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'file_type', in: 'query', required: false, description: 'Filter by file extension(s), comma-separated for groups', schema: new OA\Schema(type: 'string', example: 'jpg,jpeg,png')),
            new OA\Parameter(name: 'source', in: 'query', required: false, description: 'Filter by provenance source(s), comma-separated', schema: new OA\Schema(type: 'string', example: 'nextcloud,outlook')),
            new OA\Parameter(name: 'exclude_source', in: 'query', required: false, description: 'Exclude provenance source(s), comma-separated. Omitted, the list is unchanged.', schema: new OA\Schema(type: 'string', example: 'generated,compute')),
            new OA\Parameter(name: 'vector_state', in: 'query', required: false, description: 'Filter by vector state(s): none, pending, vectorized, failed, not_applicable, stale (comma-separated for groups). `searchable` lists what the search finds: `vectorized`, and `stale` with the entries of the version before. `not_searchable` lists `none`, `pending`, `failed`, and `stale` without entries.', schema: new OA\Schema(type: 'string', example: 'stale')),
            new OA\Parameter(name: 'origin_kind', in: 'query', required: false, description: 'Filter by origin kind: image, video, audio, calendar, document, artefact', schema: new OA\Schema(type: 'string', example: 'image')),
            new OA\Parameter(name: 'incoming', in: 'query', required: false, description: 'Filter the Incoming inbox: 1 = only incoming, 0 = exclude incoming', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'sort', in: 'query', required: false, description: 'Sort order: date_desc (default), date_asc, name_asc, name_desc, size_asc, size_desc', schema: new OA\Schema(type: 'string', example: 'date_desc')),
            new OA\Parameter(name: 'date_from', in: 'query', required: false, description: 'Unix timestamp lower bound', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'date_to', in: 'query', required: false, description: 'Unix timestamp upper bound', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 50)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Paginated file list', content: new OA\JsonContent(ref: new Model(type: FileListPage::class))),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function listFiles(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $groupKey = $request->query->get('group_key');
        $sharedFolder = $request->query->get('shared_folder');
        $listUserId = (int) $user->getId();
        $sharedMeta = null;
        if (is_string($sharedFolder) && '' !== $sharedFolder) {
            $parsed = KnowledgeFolderKind::parseId($sharedFolder);
            if (null === $parsed || !$this->sharedFileAccess->canReadFolder($user, $sharedFolder)) {
                return $this->json(['error' => 'Folder not found'], Response::HTTP_NOT_FOUND);
            }
            [$listUserId, $groupKey] = $parsed;
            $sharedMeta = [
                'resourceId' => $sharedFolder,
                'canEdit' => $this->sharedFileAccess->canEditFolder($user, $sharedFolder),
            ];
        }
        $page = max(1, (int) $request->query->get('page', 1));
        $limit = min(100, max(1, (int) $request->query->get('limit', 50)));
        $offset = ($page - 1) * $limit;

        $filters = FileListingQuery::fromRequest($request);

        $result = $this->fileListService->buildListing($listUserId, is_string($groupKey) ? $groupKey : null, $offset, $limit, $filters);

        return $this->json([
            'success' => true,
            'files' => $result['files'],
            'shared' => $sharedMeta,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $result['total'],
                'pages' => (int) ceil($result['total'] / $limit),
            ],
        ]);
    }

    #[Route('/groups', name: 'groups', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/groups',
        summary: 'Get file groups with counts',
        description: 'Without filters, every folder is returned. The same search and file filters as GET /api/v1/files limit the list to folders that contain at least one matching file, and the count is the number of matching files.',
        tags: ['Files'],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', required: false, description: 'Search in file name and content', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'file_type', in: 'query', required: false, description: 'Filter by file extension(s), comma-separated for groups', schema: new OA\Schema(type: 'string', example: 'jpg,jpeg,png')),
            new OA\Parameter(name: 'source', in: 'query', required: false, description: 'Filter by provenance source(s), comma-separated', schema: new OA\Schema(type: 'string', example: 'nextcloud,outlook')),
            new OA\Parameter(name: 'exclude_source', in: 'query', required: false, description: 'Exclude provenance source(s), comma-separated. Omitted, the counts are unchanged.', schema: new OA\Schema(type: 'string', example: 'generated,compute')),
            new OA\Parameter(name: 'vector_state', in: 'query', required: false, description: 'Filter by vector state(s), comma-separated. `searchable` and `not_searchable` as for GET /api/v1/files.', schema: new OA\Schema(type: 'string', example: 'vectorized')),
            new OA\Parameter(name: 'origin_kind', in: 'query', required: false, description: 'Filter by origin kind', schema: new OA\Schema(type: 'string', example: 'image')),
            new OA\Parameter(name: 'incoming', in: 'query', required: false, description: 'Filter the Incoming inbox: 1 = only incoming, 0 = exclude incoming', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'date_from', in: 'query', required: false, description: 'Unix timestamp lower bound', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'date_to', in: 'query', required: false, description: 'Unix timestamp upper bound', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List of file groups', content: new OA\JsonContent(ref: new Model(type: FileGroupList::class))),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function getFileGroups(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $groups = $this->fileListService->buildGroups($user->getId(), FileListingQuery::fromRequest($request));

            return $this->json(['success' => true, 'groups' => $groups]);
        } catch (\Exception $e) {
            $this->logger->error('FileController: Failed to get file groups', ['error' => $e->getMessage()]);

            return $this->json(['error' => 'Failed to load file groups'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/groups', name: 'delete_group', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/files/groups',
        summary: 'Delete a knowledge folder, its files, and any leftover vector chunks',
        tags: ['Files'],
        parameters: [
            new OA\Parameter(
                name: 'group_key',
                in: 'query',
                required: true,
                schema: new OA\Schema(type: 'string', example: 'Contracts')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Folder deleted',
                content: new OA\JsonContent(
                    required: ['success', 'deleted_files', 'deleted_chunks'],
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(property: 'deleted_files', type: 'integer', example: 2),
                        new OA\Property(property: 'deleted_chunks', type: 'integer', example: 14),
                    ],
                    type: 'object'
                )
            ),
            new OA\Response(response: 400, description: 'Missing or invalid folder name'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 500, description: 'Folder could not be deleted'),
        ]
    )]
    public function deleteGroup(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $raw = $request->query->get('group_key');
        $groupKey = is_string($raw) ? trim($raw) : '';
        if ('' === $groupKey || 'DEFAULT' === $groupKey || mb_strlen($groupKey) > 128) {
            return $this->json(['error' => 'A folder name is required'], Response::HTTP_BAD_REQUEST);
        }
        if (null !== ($reserved = $this->reservedFolder($groupKey))) {
            return $reserved;
        }

        try {
            $result = $this->fileGroupDeletionService->deleteGroup($user->getId(), $groupKey);
        } catch (\Throwable $e) {
            $this->logger->error('FileController: Failed to delete folder', [
                'group_key' => $groupKey,
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => 'Failed to delete folder'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json([
            'success' => true,
            'deleted_files' => $result['deletedFiles'],
            'deleted_chunks' => $result['deletedChunks'],
        ]);
    }

    #[Route('/facets', name: 'facets', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/facets',
        summary: 'Faceted counts per source / vector state, plus the incoming count for the tab badge',
        tags: ['Files'],
        responses: [
            new OA\Response(response: 200, description: 'Facet counts'),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function getFacets(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $facets = $this->fileRepository->getFacetsByUser($user->getId());

            return $this->json(['success' => true, 'facets' => $facets]);
        } catch (\Throwable $e) {
            $this->logger->error('FileController: Failed to compute facets', ['error' => $e->getMessage()]);

            return $this->json(['error' => 'Failed to load facets'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/accept', name: 'accept_bulk', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/accept',
        summary: 'Triage (keep) multiple incoming files: clear the incoming flag, optionally file them in a group',
        tags: ['Files'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['ids'],
                properties: [
                    new OA\Property(property: 'ids', type: 'array', items: new OA\Items(type: 'integer')),
                    new OA\Property(property: 'group_key', type: 'string', nullable: true, example: 'Contracts'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Files accepted'),
            new OA\Response(response: 400, description: 'No ids provided, or the folder is a project\'s folder'),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function acceptIncomingBulk(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = $request->toArray();
        $ids = array_values(array_filter(array_map('intval', (array) ($data['ids'] ?? []))));
        if (empty($ids)) {
            return $this->json(['error' => 'ids is required'], Response::HTTP_BAD_REQUEST);
        }

        $groupKey = isset($data['group_key']) && is_string($data['group_key']) && '' !== trim($data['group_key'])
            ? trim($data['group_key'])
            : null;
        if (null !== ($reserved = $this->reservedFolder($groupKey))) {
            return $reserved;
        }

        $files = $this->fileRepository->findByUserAndIds($user->getId(), $ids);
        $accepted = $this->fileListService->acceptMany($files, $user->getId(), $groupKey);

        return $this->json(['success' => true, 'accepted' => $accepted, 'group_key' => $groupKey]);
    }

    #[Route('/{id}/accept', name: 'accept', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/accept',
        summary: 'Triage (keep) an incoming file: clear the incoming flag, optionally file it in a group',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [new OA\Property(property: 'group_key', type: 'string', nullable: true, example: 'Contracts')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'File accepted'),
            new OA\Response(response: 400, description: 'The folder is a project\'s folder'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function acceptIncoming(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $data = $request->toArray();
        $groupKey = isset($data['group_key']) && is_string($data['group_key']) && '' !== trim($data['group_key'])
            ? trim($data['group_key'])
            : null;
        if (null !== ($reserved = $this->reservedFolder($groupKey))) {
            return $reserved;
        }

        $this->fileListService->accept($file, $user->getId(), $groupKey);

        return $this->json(['success' => true, 'id' => $id, 'group_key' => $groupKey]);
    }

    #[Route('/{id}', name: 'delete', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/files/{id}',
        summary: 'Delete a file and its vector embeddings',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'File deleted'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function deleteFile(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $this->inProject($file)) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        $ownerId = $file->getUserId();
        if ($ownerId !== $user->getId()) {
            $groupKey = $file->getGroupKey();
            $folderId = null !== $groupKey && '' !== $groupKey
                ? KnowledgeFolderKind::resourceId($ownerId, $groupKey)
                : '';
            if ('' === $folderId || !$this->sharedFileAccess->canEditFolder($user, $folderId)) {
                return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
            }
        }

        $this->documentRevisionService->deleteForFile($file);
        $this->vectorStorageFacade->deleteByFile($ownerId, $file->getId());

        if ($file->getFilePath()) {
            $this->storageService->deleteFile($file->getFilePath());
        }

        $groupKey = $file->getGroupKey();
        $this->fileRepository->delete($file);
        $this->folderShareCleanup->forgetIfEmpty($ownerId, $groupKey);

        return $this->json(['success' => true, 'message' => 'File deleted successfully']);
    }

    #[Route('/{id}/share', name: 'share', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/share',
        summary: 'Make file public and generate share link',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'File shared'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'The file or its chat was taken out of sharing after a report'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function makePublic(int $id, Request $request, MessageShareBlock $shareBlock, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $message = $this->messageRepository->findUserFileMessage($id, $user->getId());
        if (!$message) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        if ($shareBlock->refuses($message)) {
            return $this->json(['error' => 'This file was taken out of sharing after a report.'], Response::HTTP_FORBIDDEN);
        }

        $data = $request->toArray();
        $expiryDays = $data['expiry_days'] ?? 7;

        $message->setPublic(true);
        $token = $message->generateShareToken();
        if ($expiryDays > 0) {
            $message->setShareExpires(time() + ($expiryDays * 24 * 60 * 60));
        }
        $this->messageRepository->flush();

        return $this->json([
            'success' => true,
            'share_url' => '/up/'.$message->getFilePath(),
            'share_token' => $token,
            'expires_at' => $message->getShareExpires(),
            'is_public' => true,
        ]);
    }

    #[Route('/{id}/share', name: 'unshare', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/files/{id}/share',
        summary: 'Revoke public access to a file',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Share revoked'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function revokeShare(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $message = $this->messageRepository->findUserFileMessage($id, $user->getId());
        if (!$message) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $message->revokeShare();
        $this->messageRepository->flush();

        return $this->json(['success' => true, 'message' => 'Share revoked', 'is_public' => false]);
    }

    #[Route('/{id}/share', name: 'share_info', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/share',
        summary: 'Get share info for a file',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Share information'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function getShareInfo(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $message = $this->messageRepository->findUserFileMessage($id, $user->getId());
        if (!$message) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'is_public' => $message->isPublic(),
            'share_url' => $message->isPublic() ? '/up/'.$message->getFilePath() : null,
            'share_token' => $message->getShareToken(),
            'expires_at' => $message->getShareExpires(),
            'is_expired' => $message->isShareExpired(),
        ]);
    }

    #[Route('/storage-stats', name: 'storage_stats', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/storage-stats',
        summary: 'Get storage quota statistics',
        tags: ['Files'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Storage statistics. Admins and open-source mode have unlimited storage (unlimited=true). user_level is the billing plan (purchase gating); rate_limit_level is the effective group quota tier.',
            ),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function getStorageStats(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        return $this->json([
            'success' => true,
            'user_level' => $user->getRateLimitLevel(),
            'rate_limit_level' => $this->rateLimitService->resolveRateLimitLevel($user),
            'storage' => $this->storageQuotaService->getStorageStats($user),
        ]);
    }

    #[Route('/{id}/group-key', name: 'get_group_key', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/files/{id}/group-key',
        summary: 'Get group key and vectorization info',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Group key and vectorization status'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function getFileGroupKey(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $chunkInfo = $this->vectorStorageFacade->getFileChunkInfo($user->getId(), $id);
            $migrationStatus = $this->migrationService->getFileMigrationStatus($user->getId(), $id);

            return $this->json([
                'success' => true,
                'groupKey' => $chunkInfo['groupKey'],
                'isVectorized' => $chunkInfo['chunks'] > 0,
                'chunks' => $chunkInfo['chunks'],
                'status' => $file->getStatus(),
                'needsMigration' => $migrationStatus['needsMigration'],
                'mariadbChunks' => $migrationStatus['mariadbChunks'],
                'qdrantChunks' => $migrationStatus['qdrantChunks'],
            ]);
        } catch (\Throwable $e) {
            return $this->json([
                'success' => true,
                'groupKey' => null,
                'isVectorized' => 'vectorized' === $file->getStatus(),
                'chunks' => 0,
                'status' => $file->getStatus(),
                'needsMigration' => false,
                'mariadbChunks' => 0,
                'qdrantChunks' => 0,
            ]);
        }
    }

    #[Route('/{id}/migrate', name: 'migrate_vectors', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/migrate',
        summary: 'Migrate file vectors from MariaDB to Qdrant',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'Migration result'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function migrateFileVectors(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $result = $this->migrationService->migrateFile($user->getId(), $id);

            return $this->json(['success' => true, 'migrated' => $result['migrated'], 'errors' => $result['errors']]);
        } catch (\Throwable $e) {
            $this->logger->error('FileController: Migrating the vectors of a file failed', ['file_id' => $id, 'error' => $e->getMessage()]);

            return $this->json(['error' => 'Migration failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/{id}/group-key', name: 'update_group_key', methods: ['PUT'])]
    #[OA\Put(
        path: '/api/v1/files/{id}/group-key',
        summary: 'Update the groupKey for a file',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [new OA\Property(property: 'groupKey', type: 'string', example: 'customer-support')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'GroupKey updated'),
            new OA\Response(response: 400, description: 'Missing groupKey, or the folder is a project\'s folder'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function updateGroupKey(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $this->inProject($file)) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        if ($file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $data = $request->toArray();
        $newGroupKey = $data['groupKey'] ?? null;
        if (!$newGroupKey) {
            return $this->json(['error' => 'groupKey is required'], Response::HTTP_BAD_REQUEST);
        }
        if (null !== ($reserved = $this->reservedFolder(is_string($newGroupKey) ? $newGroupKey : null))) {
            return $reserved;
        }

        $previousGroupKey = $file->getGroupKey();
        $this->fileRepository->updateGroupKey($file, $newGroupKey);
        if ($previousGroupKey !== $newGroupKey) {
            $this->folderShareCleanup->forgetIfEmpty($user->getId(), $previousGroupKey);
        }

        $chunksUpdated = $this->vectorStorageFacade->updateGroupKey($user->getId(), $file->getId(), $newGroupKey);

        return $this->json(['success' => true, 'chunksUpdated' => $chunksUpdated]);
    }

    #[Route('/{id}/group-key', name: 'clear_group_key', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/files/{id}/group-key',
        summary: 'Remove a file from its knowledge group (keeps the file and its vectors)',
        description: 'Clears BGROUPKEY and moves the file\'s vector chunks to the ungrouped DEFAULT bucket. The file stays searchable by AI — only its folder membership is removed; nothing is deleted.',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [
            new OA\Response(response: 200, description: 'File removed from its group'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function clearGroupKey(int $id, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $this->inProject($file)) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        if ($file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $previousGroupKey = $file->getGroupKey();
        $file->setGroupKey(null);
        $this->fileRepository->save($file);
        $this->folderShareCleanup->forgetIfEmpty($user->getId(), $previousGroupKey);

        // Keep the vectors — just move them to the ungrouped DEFAULT bucket so
        // the file stays searchable globally but no longer belongs to a folder.
        $chunksUpdated = $this->vectorStorageFacade->updateGroupKey($user->getId(), $file->getId(), 'DEFAULT');

        return $this->json(['success' => true, 'chunksUpdated' => $chunksUpdated]);
    }

    #[Route('/check-stale', name: 'check_stale', methods: ['POST'], priority: 10)]
    #[OA\Post(
        path: '/api/v1/files/check-stale',
        summary: 'Bulk-check which synced source files drifted (are stale) or are missing',
        description: 'Lets a sync client poll the knowledge base cheaply instead of re-uploading everything: it sends its current (source_id, source_etag) list and gets back which knowledge files are stale (etag drifted or explicitly marked), missing (never ingested or deleted), or current. Stale files stay searchable until re-vectorized.',
        tags: ['Files'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['items'],
                properties: [
                    new OA\Property(property: 'source', type: 'string', example: 'nextcloud', description: 'Provenance source the ids belong to. Defaults to nextcloud.'),
                    new OA\Property(
                        property: 'items',
                        type: 'array',
                        items: new OA\Items(
                            properties: [
                                new OA\Property(property: 'source_id', type: 'string', example: '12345'),
                                new OA\Property(property: 'source_etag', type: 'string', example: 'a1b2c3', nullable: true),
                            ],
                            type: 'object',
                        ),
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Per-item status list + counts',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'success', type: 'boolean', example: true),
                        new OA\Property(
                            property: 'results',
                            type: 'array',
                            items: new OA\Items(
                                properties: [
                                    new OA\Property(property: 'source_id', type: 'string', example: '12345'),
                                    new OA\Property(property: 'status', type: 'string', enum: ['current', 'stale', 'missing'], example: 'stale'),
                                    new OA\Property(property: 'file_id', type: 'integer', nullable: true, example: 42),
                                    new OA\Property(property: 'stored_etag', type: 'string', nullable: true, example: 'a1b2c3'),
                                    new OA\Property(property: 'vector_state', type: 'string', enum: File::VECTOR_STATES, nullable: true, example: 'vectorized', description: 'Search index state of the stored file; null when Synaplan does not hold it.'),
                                ],
                                type: 'object',
                            ),
                        ),
                        new OA\Property(property: 'counts', type: 'object', example: ['current' => 8, 'stale' => 1, 'missing' => 1]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid input'),
            new OA\Response(response: 401, description: 'Not authenticated'),
        ]
    )]
    public function checkStale(Request $request, #[CurrentUser] ?User $user, SourceStaleCheck $sourceStaleCheck, \App\Service\PlatformLink\SourceInstanceResolver $instances): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode((string) $request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        $source = isset($data['source']) && is_string($data['source']) && '' !== trim($data['source'])
            ? trim($data['source'])
            : 'nextcloud';

        $items = $data['items'] ?? null;
        if (!is_array($items)) {
            return $this->json(['error' => 'items (array of {source_id, source_etag}) is required'], Response::HTTP_BAD_REQUEST);
        }

        $check = $sourceStaleCheck->check($user->getId(), $source, $items, $instances->fromRequest($request));

        return $this->json(['success' => true, ...$check]);
    }

    #[Route('/{id}/mark-stale', name: 'mark_stale', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/mark-stale',
        summary: 'Mark a knowledge file stale (its source changed and it needs re-vectorizing)',
        description: 'Sets the explicit stale marker. The old vectors stay in place and searchable until the file is re-vectorized, so answers degrade gracefully rather than dropping the document.',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [new OA\Property(property: 'source_etag', type: 'string', example: 'z9y8x7', description: 'Optional new source etag to record alongside the stale marker.')]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'File marked stale'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found'),
        ]
    )]
    public function markStale(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }
        if ($file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode((string) $request->getContent(), true);
        if (is_array($data) && isset($data['source_etag']) && '' !== trim((string) $data['source_etag'])) {
            $file->setSourceEtag(trim((string) $data['source_etag']));
        }

        $file->setStale(true);
        // Reflect staleness in the persisted vector state so the file manager
        // badge + `?vector_state=stale` filter see it immediately. Only a file
        // that actually carries vectors reads as "stale"; one without vectors
        // stays in its current pre-vectorized state.
        if (File::VECTOR_STATE_VECTORIZED === $file->getVectorState() || $file->getChunkCount() > 0) {
            $file->setVectorState(File::VECTOR_STATE_STALE);
        }
        $this->fileRepository->save($file, true);

        return $this->json([
            'success' => true,
            'id' => (int) $file->getId(),
            'stale' => true,
            'vector_state' => $file->getVectorState(),
        ]);
    }

    #[Route('/{id}/re-vectorize', name: 're_vectorize', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/files/{id}/re-vectorize',
        summary: 'Re-vectorize a file',
        tags: ['Files'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [new OA\Property(property: 'groupKey', type: 'string', example: 'customer-support')]
            )
        ),
        responses: [
            new FileReadingAnswer('File re-vectorized'),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 404, description: 'File not found or missing on disk'),
            new OA\Response(response: 409, description: 'The file is still being read (code `already_reading`)'),
            new OA\Response(response: 422, description: 'Text extraction produced no content'),
            new OA\Response(response: 500, description: 'Vectorization or extraction failed'),
        ]
    )]
    public function reVectorize(int $id, Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $file = $this->fileRepository->find($id);
        if (!$file || $file->getUserId() !== $user->getId()) {
            return $this->json(['error' => 'File not found'], Response::HTTP_NOT_FOUND);
        }

        $data = $request->toArray();
        // Into a project's folder, or out of it, a file goes through the project only.
        $groupKey = ($this->inProject($file) ? null : $data['groupKey'] ?? null) ?? $file->getGroupKey() ?? '';
        if (!$this->inProject($file) && null !== ($reserved = $this->reservedFolder((string) $groupKey))) {
            return $reserved;
        }
        $result = $this->uploadService->reVectorize($file, $user, $groupKey);

        if ($result['success']) {
            return $this->json($result);
        }

        return $this->json($result, self::readingStatus($result['errorType'] ?? null));
    }

    private static function readingStatus(?string $errorType): int
    {
        return match ($errorType) {
            'not_found' => Response::HTTP_NOT_FOUND,
            'rate_limited' => Response::HTTP_TOO_MANY_REQUESTS,
            'already_reading' => Response::HTTP_CONFLICT,
            'empty_content', 'not_extractable' => Response::HTTP_UNPROCESSABLE_ENTITY,
            default => Response::HTTP_INTERNAL_SERVER_ERROR,
        };
    }

    private function streamExportedPdf(File $file, bool $inline): Response
    {
        $ext = DocumentThumbnailGenerator::extensionOf($file);
        $needsEngine = !DocumentThumbnailGenerator::isPdf($ext);
        if ($needsEngine && !$this->officeConverter->isEnabled()) {
            return $this->json(['error' => 'Office conversion is not configured'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $path = $this->documentExportService->exportToPdf($file);
        if (null === $path) {
            return $this->json(
                ['error' => 'Export failed'],
                $needsEngine ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_NOT_FOUND,
            );
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(
            $inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            DocumentExportService::pdfDownloadName($file),
        );
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-cache, must-revalidate');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function isFileAccessibleByUser(File $file, User $user): bool
    {
        if ($file->getUserId() === $user->getId()) {
            return true;
        }

        if (0 === $file->getUserId()) {
            $sessionId = $file->getUserSessionId();
            if ($sessionId) {
                $widgetSession = $this->widgetSessionRepository->find($sessionId);
                if ($widgetSession) {
                    $widget = $this->widgetService->getWidgetById($widgetSession->getWidgetId());
                    if ($widget && $widget->getOwnerId() === $user->getId()) {
                        return true;
                    }
                }
            }
        }

        return $this->sharedFileAccess->canRead($user, $file);
    }

    /**
     * A project's sources are moved and removed through the project
     * (`/api/v1/projects/{uuid}/sources`), never through these routes.
     */
    private function inProject(File $file): bool
    {
        return Project::isGroupKey((string) $file->getGroupKey());
    }

    private function reservedFolder(?string $groupKey): ?JsonResponse
    {
        return null !== $groupKey && Project::isGroupKey($groupKey)
            ? $this->json(['error' => 'This folder belongs to a project'], Response::HTTP_BAD_REQUEST)
            : null;
    }

    /**
     * Optional catalog-key overrides from multipart fields or a JSON body.
     */
    private function processModelHints(Request $request): ProcessModelHints|JsonResponse
    {
        try {
            return ProcessModelHints::fromRequest($request, $this->modelRepository);
        } catch (InvalidProcessModelHintException $e) {
            return $this->json([
                'error' => $e->getMessage(),
                'code' => $e->errorCode,
            ], Response::HTTP_BAD_REQUEST);
        }
    }
}
