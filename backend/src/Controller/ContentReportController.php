<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\Message\ContentModerationService;
use App\Service\Moderation\ContentNotReportableException;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Reporting content from inside the app (Apple App Review Guideline 1.2,
 * Google Play's AI-generated content policy, DSA Art. 16).
 *
 * A signed-in person flags a message or file they can see. In their own chat
 * that is feedback on an AI answer; in content someone shared with them or
 * published, it is a report against that content. The server decides which.
 * Operator review lives in {@see AdminModerationController}; the public page
 * of a shared chat reports through {@see SharedChatReportController}.
 */
#[Route('/api/v1/moderation')]
#[OA\Tag(name: 'Moderation')]
final class ContentReportController extends AbstractController
{
    public function __construct(
        private readonly ContentModerationService $moderationService,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $contentReportLimiter,
    ) {
    }

    #[Route('/reports', name: 'moderation_report_create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/moderation/reports',
        summary: 'Report objectionable content',
        tags: ['Moderation']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['contentType', 'contentId', 'reason'],
            properties: [
                new OA\Property(property: 'contentType', type: 'string', enum: ['message', 'file'], example: 'message'),
                new OA\Property(property: 'contentId', type: 'integer', example: 12345),
                new OA\Property(property: 'reason', type: 'string', enum: ['spam', 'harassment', 'hate_speech', 'violence', 'sexual_content', 'csae', 'illegal', 'other', 'inaccurate', 'harmful_advice'], example: 'harassment', description: 'inaccurate and harmful_advice fit an AI answer in your own chat'),
                new OA\Property(property: 'details', type: 'string', nullable: true, description: 'Optional free-text context (max 2000 chars)'),
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'Report received',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'success', type: 'boolean', example: true),
            new OA\Property(property: 'reportId', type: 'integer', nullable: true, example: 42),
            new OA\Property(property: 'kind', type: 'string', enum: ['ai_output', 'shared_content'], example: 'ai_output', description: 'ai_output: feedback on an AI answer in your own chat; shared_content: content someone else shared'),
        ])
    )]
    #[OA\Response(response: 400, description: 'Invalid content type or reason')]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 404, description: 'Content not found, or not visible to you')]
    #[OA\Response(response: 429, description: 'Too many reports')]
    public function create(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->contentReportLimiter->create('user:'.$user->getId())->consume()->isAccepted()) {
            return $this->json(['error' => 'Too many reports. Please try again later.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $decoded = json_decode($request->getContent(), true);
        $body = is_array($decoded) ? $decoded : [];

        $contentType = isset($body['contentType']) && is_string($body['contentType']) ? $body['contentType'] : '';
        $contentId = isset($body['contentId']) && is_numeric($body['contentId']) ? (int) $body['contentId'] : 0;
        $reason = isset($body['reason']) && is_string($body['reason']) ? $body['reason'] : '';
        $details = isset($body['details']) && is_string($body['details']) ? $body['details'] : null;

        if ('' === $contentType || $contentId <= 0 || '' === $reason) {
            return $this->json(['error' => 'contentType, contentId and reason are required'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $report = $this->moderationService->report($user, $contentType, $contentId, $reason, $details);
        } catch (ContentNotReportableException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to store content report', ['error' => $e->getMessage()]);

            return $this->json(['error' => 'Failed to store report'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json([
            'success' => true,
            'reportId' => $report->getId(),
            'kind' => $report->getKind(),
        ], Response::HTTP_CREATED);
    }
}
