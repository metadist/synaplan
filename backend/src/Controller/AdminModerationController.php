<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\ContentReport;
use App\Entity\User;
use App\Repository\ContentReportRepository;
use App\Repository\UserRepository;
use App\Service\Message\ContentModerationService;
use App\Service\Moderation\ModerationDecisionService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Operator-facing content moderation: review reports, remove shared content
 * from sharing (or restore it), and suspend or ban accounts.
 */
#[Route('/api/v1/admin/moderation')]
#[OA\Tag(name: 'Admin Moderation')]
#[IsGranted('ROLE_ADMIN')]
final class AdminModerationController extends AbstractController
{
    public function __construct(
        private readonly ContentModerationService $moderationService,
        private readonly ContentReportRepository $reportRepository,
        private readonly UserRepository $userRepository,
        private readonly ModerationDecisionService $decisions,
    ) {
    }

    #[Route('/reports', name: 'admin_moderation_reports', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/moderation/reports',
        summary: 'List content reports',
        tags: ['Admin Moderation'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['open', 'reviewed', 'actioned', 'dismissed'])),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 25)),
        ]
    )]
    #[OA\Response(
        response: 200,
        description: 'Paginated content reports',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'reports', type: 'array', items: new OA\Items(ref: '#/components/schemas/ModerationReport')),
            new OA\Property(property: 'total', type: 'integer', example: 3),
        ])
    )]
    public function listReports(Request $request): JsonResponse
    {
        $status = $request->query->get('status');
        $status = is_string($status) && '' !== $status ? $status : null;
        $page = $request->query->getInt('page', 1);
        $perPage = $request->query->getInt('perPage', 25);

        $result = $this->moderationService->listReports($status, $page, $perPage);

        return $this->json([
            'reports' => array_map(fn (ContentReport $r) => $this->serializeReport($r), $result['reports']),
            'total' => $result['total'],
        ]);
    }

    #[Route('/reports/{id}', name: 'admin_moderation_report_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    #[OA\Patch(
        path: '/api/v1/admin/moderation/reports/{id}',
        summary: 'Update a content report status',
        tags: ['Admin Moderation']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['status'],
            properties: [
                new OA\Property(property: 'status', type: 'string', enum: ['open', 'reviewed', 'actioned', 'dismissed']),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Updated report',
        content: new OA\JsonContent(ref: '#/components/schemas/ModerationReport')
    )]
    #[OA\Response(response: 400, description: 'Invalid status')]
    #[OA\Response(response: 404, description: 'Report not found')]
    public function updateReport(int $id, Request $request, #[CurrentUser] ?User $admin): JsonResponse
    {
        $report = $this->reportRepository->find($id);
        if (null === $report) {
            return $this->json(['error' => 'Report not found'], Response::HTTP_NOT_FOUND);
        }

        $decoded = json_decode($request->getContent(), true);
        $body = is_array($decoded) ? $decoded : [];
        $status = isset($body['status']) && is_string($body['status']) ? $body['status'] : '';

        try {
            $this->moderationService->updateReportStatus($report, $status, (int) $admin?->getId());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json($this->serializeReport($report));
    }

    #[Route('/reports/{id}/decision', name: 'admin_moderation_report_decision', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[OA\Post(
        path: '/api/v1/admin/moderation/reports/{id}/decision',
        summary: 'Decide a content report',
        description: 'remove: shared content leaves sharing for good (public link, shares with people and groups, public file link), the owner cannot share it again, every open report on it closes, and reporter and owner are emailed. dismiss: no violation; the reporter of shared content is emailed. review: feedback on an AI answer was read; nobody is emailed.',
        tags: ['Admin Moderation']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['decision'],
            properties: [
                new OA\Property(property: 'decision', type: 'string', enum: ['remove', 'dismiss', 'review'], example: 'remove'),
                new OA\Property(property: 'note', type: 'string', maxLength: 2000, nullable: true, example: 'Insults aimed at a named person.', description: 'Sent to the owner with a removal'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Decided report', content: new OA\JsonContent(ref: '#/components/schemas/ModerationReport'))]
    #[OA\Response(response: 400, description: 'Unknown decision, or one that does not fit the report')]
    #[OA\Response(response: 404, description: 'Report not found')]
    #[OA\Response(response: 409, description: 'The report is already decided, or the reported content no longer exists')]
    public function decide(int $id, Request $request, #[CurrentUser] User $admin): JsonResponse
    {
        $report = $this->reportRepository->find($id);
        if (null === $report) {
            return $this->json(['error' => 'Report not found'], Response::HTTP_NOT_FOUND);
        }
        if (ContentReport::STATUS_OPEN !== $report->getStatus()) {
            return $this->json(['error' => 'This report is already decided.'], Response::HTTP_CONFLICT);
        }
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        $decision = is_string($body['decision'] ?? null) ? $body['decision'] : '';
        $note = is_string($body['note'] ?? null) ? $body['note'] : null;

        try {
            $this->decisions->decide($report, $decision, $note, (int) $admin->getId());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json($this->serializeReport($report));
    }

    #[Route('/reports/{id}/restore', name: 'admin_moderation_report_restore', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[OA\Post(
        path: '/api/v1/admin/moderation/reports/{id}/restore',
        summary: 'Let the owner share removed content again',
        description: 'Lifts the block a removal set. Nothing is shared again by itself; the owner is emailed that they may share it again.',
        tags: ['Admin Moderation']
    )]
    #[OA\Response(response: 200, description: 'Report with the block lifted', content: new OA\JsonContent(ref: '#/components/schemas/ModerationReport'))]
    #[OA\Response(response: 404, description: 'Report not found')]
    #[OA\Response(response: 409, description: 'The content is not removed from sharing')]
    public function restore(int $id, #[CurrentUser] User $admin): JsonResponse
    {
        $report = $this->reportRepository->find($id);
        if (null === $report) {
            return $this->json(['error' => 'Report not found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->decisions->restore($report, (int) $admin->getId());
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json($this->serializeReport($report));
    }

    #[Route('/users/{id}/status', name: 'admin_moderation_user_status', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    #[OA\Patch(
        path: '/api/v1/admin/moderation/users/{id}/status',
        summary: 'Suspend, ban, or reactivate a user account',
        tags: ['Admin Moderation']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['status'],
            properties: [
                new OA\Property(property: 'status', type: 'string', enum: ['active', 'suspended', 'banned']),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Updated account status',
        content: new OA\JsonContent(properties: [
            new OA\Property(property: 'id', type: 'integer', example: 9),
            new OA\Property(property: 'email', type: 'string', example: 'user@example.com'),
            new OA\Property(property: 'accountStatus', type: 'string', enum: ['active', 'suspended', 'banned'], example: 'suspended'),
        ])
    )]
    #[OA\Response(response: 400, description: 'Invalid status')]
    #[OA\Response(response: 404, description: 'User not found')]
    public function updateUserStatus(int $id, Request $request, #[CurrentUser] ?User $admin): JsonResponse
    {
        $user = $this->userRepository->find($id);
        if (null === $user) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        if ($user->getId() === $admin?->getId()) {
            return $this->json(['error' => 'You cannot change your own account status'], Response::HTTP_BAD_REQUEST);
        }

        $decoded = json_decode($request->getContent(), true);
        $body = is_array($decoded) ? $decoded : [];
        $status = isset($body['status']) && is_string($body['status']) ? $body['status'] : '';

        try {
            $this->moderationService->setAccountStatus($user, $status);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return $this->json([
            'id' => $user->getId(),
            'email' => $user->getMail(),
            'accountStatus' => $user->getAccountStatus(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeReport(ContentReport $r): array
    {
        $reportedUser = null !== $r->getReportedUserId() ? $this->userRepository->find($r->getReportedUserId()) : null;
        $reporter = ContentReport::ANONYMOUS_REPORTER !== $r->getReporterId() ? $this->userRepository->find($r->getReporterId()) : null;

        return [
            'id' => $r->getId(),
            'kind' => $r->getKind(),
            'contentType' => $r->getContentType(),
            'contentId' => $r->getContentId(),
            'chatId' => $r->getChatId(),
            'reason' => $r->getReason(),
            'details' => $r->getDetails(),
            'snapshot' => $r->getSnapshot(),
            'status' => $r->getStatus(),
            'action' => $r->getAction(),
            'decisionNote' => $r->getDecisionNote(),
            'notifiedAt' => $r->getNotifiedAt(),
            'blocked' => $this->decisions->isBlocked($r),
            'reporterId' => $r->getReporterId(),
            'reporterEmail' => $reporter?->getMail() ?? $r->getReporterEmail(),
            'reportedUserId' => $r->getReportedUserId(),
            'reportedUserEmail' => $reportedUser?->getMail(),
            'reportedUserStatus' => $reportedUser?->getAccountStatus(),
            'created' => $r->getCreated(),
            'reviewedBy' => $r->getReviewedBy(),
            'reviewedAt' => $r->getReviewedAt(),
        ];
    }
}
