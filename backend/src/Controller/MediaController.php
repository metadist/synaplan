<?php

declare(strict_types=1);

namespace App\Controller;

use App\AI\Exception\ProviderException;
use App\Entity\User;
use App\Service\Exception\BudgetExhaustedException;
use App\Service\Exception\NoModelAvailableException;
use App\Service\Exception\RateLimitExceededException;
use App\Service\Media\MediaGenerationServiceInterface;
use App\Service\Media\WebMediaAnswer;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/api/v1/media', name: 'api_media_')]
#[OA\Tag(name: 'Media')]
final class MediaController extends AbstractController
{
    public function __construct(
        private MediaGenerationServiceInterface $mediaService,
        private WebMediaAnswer $webMedia,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/generate-from-images', name: 'generate_from_images', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/media/generate-from-images',
        summary: 'Generate a new image from 1-2 input images and a text prompt (pic2pic)',
        description: 'Upload 1 or 2 reference images plus a text instruction to generate a new composite image. Supports OpenAI Responses API and Google Nano Banana.',
        security: [['Bearer' => []]],
        tags: ['Media']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new OA\Schema(
                required: ['prompt', 'image1'],
                properties: [
                    new OA\Property(property: 'prompt', type: 'string', description: 'Instruction for combining/editing the images'),
                    new OA\Property(property: 'image1', type: 'string', format: 'binary', description: 'First input image (required)'),
                    new OA\Property(property: 'image2', type: 'string', format: 'binary', description: 'Second input image (optional)'),
                    new OA\Property(property: 'modelId', type: 'integer', description: 'Specific model ID', nullable: true),
                ]
            )
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Image generated successfully',
        content: new OA\JsonContent(
            required: ['success', 'file', 'provider', 'model'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'file',
                    type: 'object',
                    required: ['url', 'type', 'mimeType'],
                    properties: [
                        new OA\Property(property: 'url', type: 'string'),
                        new OA\Property(property: 'type', type: 'string', example: 'image'),
                        new OA\Property(property: 'mimeType', type: 'string', example: 'image/png'),
                    ]
                ),
                new OA\Property(property: 'provider', type: 'string', example: 'openai'),
                new OA\Property(property: 'model', type: 'string', example: 'gpt-image-2.5-flare'),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid request')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 422, description: 'No models available')]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    #[OA\Response(response: 500, description: 'Generation failed')]
    public function generateFromImages(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $prompt = trim((string) $request->request->get('prompt', ''));
        $modelId = $request->request->get('modelId') ? (int) $request->request->get('modelId') : null;

        $imagePaths = [];
        foreach (['image1', 'image2'] as $field) {
            $file = $request->files->get($field);
            if ($file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile && $file->isValid()) {
                $realPath = $file->getRealPath();
                if (false === $realPath) {
                    return $this->json(['error' => "Failed to read uploaded file: {$field}"], Response::HTTP_BAD_REQUEST);
                }
                $imagePaths[] = $realPath;
            }
        }

        if (empty($imagePaths)) {
            return $this->json(['error' => 'At least one input image (image1) is required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $result = $this->mediaService->generateFromImages($user, $prompt, $imagePaths, $modelId);

            return $this->json($result);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (RateLimitExceededException|BudgetExhaustedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_TOO_MANY_REQUESTS, $e instanceof RateLimitExceededException ? $e->headers() : []);
        } catch (NoModelAvailableException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ProviderException $e) {
            $this->logger->error('Pic2pic generation provider error', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ] + $e->logContext());

            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (\RuntimeException $e) {
            $this->logger->error('Pic2pic generation failed', [
                'user_id' => $user->getId(),
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/generate', name: 'generate', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/media/generate',
        summary: 'Generate image or video from text prompt',
        description: 'Image generation returns the file. Video generation starts a background job and returns its id; poll GET /api/v1/media/video/jobs/{jobId}. The request does not wait for a render.',
        security: [['Bearer' => []]],
        tags: ['Media']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['prompt', 'type'],
            properties: [
                new OA\Property(
                    property: 'prompt',
                    type: 'string',
                    description: 'Text description of the media to generate',
                    example: 'A beautiful sunset over mountains with orange sky'
                ),
                new OA\Property(
                    property: 'type',
                    type: 'string',
                    enum: ['image', 'video'],
                    description: 'Type of media to generate',
                    example: 'image'
                ),
                new OA\Property(
                    property: 'modelId',
                    type: 'integer',
                    description: 'Specific model ID to use (uses user default TEXT2PIC or TEXT2VID model if omitted)',
                    nullable: true,
                    example: 53
                ),
                new OA\Property(
                    property: 'resolution',
                    type: 'string',
                    enum: ['720p', '1080p', '4K'],
                    description: 'Output resolution for video generation. Falls back to the model\'s default_resolution (1080p for current Veo 3.1 tiers) when omitted or unsupported by the chosen model. Ignored for type=image.',
                    nullable: true,
                    example: '1080p'
                ),
                new OA\Property(
                    property: 'size',
                    type: 'string',
                    description: 'For type=image: "auto" (the model picks the shape from the prompt) or WIDTHxHEIGHT, each side 256 to 4096, shape between 1:8 and 8:1. The model renders the nearest size it supports; the response reports the size of the stored file. Without size and aspect_ratio a model that takes pixel sizes renders 1024x1024 and any other its own default shape. Not together with aspect_ratio. Refused for type=video.',
                    nullable: true,
                    example: '1024x1536'
                ),
                new OA\Property(
                    property: 'aspect_ratio',
                    type: 'string',
                    description: 'For type=image: WIDTH:HEIGHT with whole numbers from 1 to 99, between 1:8 and 8:1. The model renders the nearest ratio it supports. Not together with size. Refused for type=video.',
                    nullable: true,
                    example: '3:4'
                ),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Media generated successfully',
        content: new OA\JsonContent(
            required: ['success', 'file', 'provider', 'model'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(
                    property: 'file',
                    type: 'object',
                    required: ['url', 'type', 'mimeType'],
                    properties: [
                        new OA\Property(
                            property: 'url',
                            type: 'string',
                            description: 'Relative URL to download the generated file',
                            example: '/api/v1/files/uploads/01/000/00001/2026/02/media_1_openai_1740000000_9f3a1c7e.png'
                        ),
                        new OA\Property(
                            property: 'type',
                            type: 'string',
                            enum: ['image', 'video'],
                            example: 'image'
                        ),
                        new OA\Property(
                            property: 'mimeType',
                            type: 'string',
                            example: 'image/png'
                        ),
                    ]
                ),
                new OA\Property(property: 'provider', type: 'string', example: 'openai'),
                new OA\Property(property: 'model', type: 'string', example: 'dall-e-3'),
                new OA\Property(
                    property: 'resolution',
                    type: 'string',
                    enum: ['720p', '1080p', '4K'],
                    description: 'Resolution that was actually used for this generation (after normalization). Only present for type=video.',
                    nullable: true,
                    example: '720p'
                ),
                new OA\Property(
                    property: 'size',
                    type: 'string',
                    description: 'WIDTHxHEIGHT of the stored picture, which may differ from the requested size. Only present for type=image.',
                    nullable: true,
                    example: '1024x1536'
                ),
            ]
        )
    )]
    #[OA\Response(
        response: 202,
        description: 'Video generation started. Poll the job; this request does not wait for the file.',
        content: new OA\JsonContent(
            required: ['success', 'status', 'jobId', 'provider', 'model'],
            properties: [
                new OA\Property(property: 'success', type: 'boolean', example: true),
                new OA\Property(property: 'status', type: 'string', example: 'processing'),
                new OA\Property(property: 'jobId', type: 'string'),
                new OA\Property(property: 'provider', type: 'string', example: 'google'),
                new OA\Property(property: 'model', type: 'string', example: 'veo-3.1'),
                new OA\Property(property: 'resolution', type: 'string', nullable: true, example: '1080p'),
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid request (missing prompt, invalid type, or a malformed size or aspect_ratio)',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Prompt is required'),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(
        response: 422,
        description: 'No models available for requested media type',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'No model available for image generation'),
            ]
        )
    )]
    #[OA\Response(
        response: 429,
        description: 'Rate limit exceeded',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Rate limit exceeded for IMAGES. Used: 10/10'),
            ]
        )
    )]
    #[OA\Response(response: 500, description: 'Media generation failed')]
    public function generate(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        $prompt = trim((string) ($data['prompt'] ?? ''));
        $type = trim((string) ($data['type'] ?? ''));
        $modelId = isset($data['modelId']) ? (int) $data['modelId'] : null;
        $resolution = isset($data['resolution']) && is_string($data['resolution']) && '' !== $data['resolution']
            ? $data['resolution']
            : null;

        try {
            $answer = $this->webMedia->answer($user, $prompt, $type, $modelId, $resolution, $data['size'] ?? null, $data['aspect_ratio'] ?? null);

            return $this->json($answer['body'], $answer['status']);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (RateLimitExceededException|BudgetExhaustedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_TOO_MANY_REQUESTS, $e instanceof RateLimitExceededException ? $e->headers() : []);
        } catch (NoModelAvailableException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ProviderException $e) {
            $this->logger->error('Media generation provider error', [
                'user_id' => $user->getId(),
                'type' => $type,
                'error' => $e->getMessage(),
            ] + $e->logContext());

            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (\RuntimeException $e) {
            $this->logger->error('Media generation failed', [
                'user_id' => $user->getId(),
                'type' => $type,
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/video/start', name: 'video_start', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/media/video/start',
        summary: 'Start async video generation (non-blocking)',
        description: 'Starts a video generation job and returns a job ID immediately. Poll GET /api/v1/media/video/jobs/{jobId} for status.',
        security: [['Bearer' => []]],
        tags: ['Media']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['prompt'],
            properties: [
                new OA\Property(property: 'prompt', type: 'string', description: 'Text description of the video to generate'),
                new OA\Property(property: 'modelId', type: 'integer', description: 'Specific model ID (uses default TEXT2VID if omitted)', nullable: true),
                new OA\Property(
                    property: 'resolution',
                    type: 'string',
                    enum: ['720p', '1080p', '4K'],
                    description: 'Output resolution. Falls back to the model\'s default_resolution (1080p for current Veo 3.1 tiers) when omitted or unsupported.',
                    nullable: true,
                    example: '1080p'
                ),
            ]
        )
    )]
    #[OA\Response(
        response: 202,
        description: 'Video generation started',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'jobId', type: 'string'),
                new OA\Property(property: 'status', type: 'string', example: 'processing'),
                new OA\Property(property: 'provider', type: 'string'),
                new OA\Property(property: 'model', type: 'string'),
                new OA\Property(property: 'resolution', type: 'string', example: '1080p'),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Invalid request')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 422, description: 'No video model available')]
    #[OA\Response(response: 429, description: 'Rate limit exceeded')]
    #[OA\Response(response: 500, description: 'Failed to start generation')]
    public function startVideo(
        Request $request,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $data = json_decode($request->getContent(), true);
        $prompt = trim((string) ($data['prompt'] ?? ''));
        $modelId = isset($data['modelId']) ? (int) $data['modelId'] : null;
        $resolution = isset($data['resolution']) && is_string($data['resolution']) && '' !== $data['resolution']
            ? $data['resolution']
            : null;

        try {
            $result = $this->mediaService->startVideoGeneration($user, $prompt, $modelId, $resolution);

            return $this->json($result, Response::HTTP_ACCEPTED);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (RateLimitExceededException|BudgetExhaustedException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_TOO_MANY_REQUESTS, $e instanceof RateLimitExceededException ? $e->headers() : []);
        } catch (NoModelAvailableException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ProviderException $e) {
            $this->logger->error('Async video start failed', [
                'user_id' => $user->getId(),
                'provider' => $e->getProviderName(),
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/video/jobs/{jobId}', name: 'video_status', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/media/video/jobs/{jobId}',
        summary: 'Poll async video generation status',
        description: 'Check the status of a video generation job. Returns "processing" while generating, "completed" with file URL when done, or "failed" with error.',
        security: [['Bearer' => []]],
        tags: ['Media']
    )]
    #[OA\Parameter(name: 'jobId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(
        response: 200,
        description: 'Job status',
        content: new OA\JsonContent(
            required: ['status'],
            properties: [
                new OA\Property(property: 'status', type: 'string', enum: ['processing', 'completed', 'failed']),
                new OA\Property(
                    property: 'file',
                    type: 'object',
                    nullable: true,
                    properties: [
                        new OA\Property(property: 'url', type: 'string'),
                        new OA\Property(property: 'type', type: 'string', example: 'video'),
                        new OA\Property(property: 'mimeType', type: 'string', example: 'video/mp4'),
                    ]
                ),
                new OA\Property(property: 'elapsed_seconds', type: 'integer'),
                new OA\Property(property: 'error', type: 'string', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Job not found or expired')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    public function videoStatus(
        string $jobId,
        #[CurrentUser] ?User $user,
    ): JsonResponse {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $result = $this->mediaService->checkVideoJob($user, $jobId);

            return $this->json($result);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (ProviderException $e) {
            $this->logger->error('Video job poll failed', [
                'user_id' => $user->getId(),
                'job_id' => $jobId,
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (\RuntimeException $e) {
            $this->logger->error('Video job storage failed', [
                'user_id' => $user->getId(),
                'job_id' => $jobId,
                'error' => $e->getMessage(),
            ]);

            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
