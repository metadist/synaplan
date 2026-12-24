<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Project\Board\ProjectBoardUsage;
use App\Service\Usage\AdminUsageService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin › Usage: how the project board is used. Sums over the whole
 * install; no project, person or content is named.
 */
#[OA\Tag(name: 'Admin Usage')]
#[IsGranted('ROLE_ADMIN')]
final class AdminProjectBoardUsageController extends AbstractController
{
    public function __construct(
        private readonly ProjectBoardUsage $usage,
    ) {
    }

    #[Route('/api/v1/admin/usage/project-board', name: 'admin_usage_project_board', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/usage/project-board',
        operationId: 'getAdminProjectBoardUsage',
        summary: 'How the project board is used, in counts',
        description: 'What the AI wrote and what was taken back, how proposals were answered, how often boards were opened, and how many projects are still used in their third week. `thirdWeek` does not depend on the period.',
        tags: ['Admin Usage'],
        parameters: [
            new OA\Parameter(name: 'period', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: AdminUsageService::PERIODS, default: '30d')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The counts', content: new OA\JsonContent(
                required: ['success', 'period', 'enabled', 'changes', 'proposals', 'opens', 'thirdWeek', 'goals'],
                properties: [
                    new OA\Property(property: 'success', type: 'boolean', example: true),
                    new OA\Property(property: 'period', type: 'string', example: '30d'),
                    new OA\Property(property: 'enabled', type: 'boolean', example: true, description: 'Whether anybody on this install has the board'),
                    new OA\Property(property: 'changes', type: 'object', required: ['written', 'undone', 'removed'], properties: [
                        new OA\Property(property: 'written', type: 'integer', example: 75, description: 'Changes the AI wrote without asking'),
                        new OA\Property(property: 'undone', type: 'integer', example: 3, description: 'Those taken back with Undo'),
                        new OA\Property(property: 'removed', type: 'integer', example: 2, description: 'Items the AI added that a person removed by hand'),
                    ]),
                    new OA\Property(property: 'proposals', type: 'object', required: ['accepted', 'rejected', 'waiting'], properties: [
                        new OA\Property(property: 'accepted', type: 'integer', example: 18),
                        new OA\Property(property: 'rejected', type: 'integer', example: 7),
                        new OA\Property(property: 'waiting', type: 'integer', example: 6),
                    ]),
                    new OA\Property(property: 'opens', type: 'object', required: ['times', 'projects'], properties: [
                        new OA\Property(property: 'times', type: 'integer', example: 43),
                        new OA\Property(property: 'projects', type: 'integer', example: 5),
                    ]),
                    new OA\Property(property: 'thirdWeek', type: 'object', required: ['withBoard', 'withoutBoard'], properties: [
                        new OA\Property(property: 'withBoard', type: 'object', required: ['projects', 'used'], description: 'Projects whose board was opened in their first two weeks', properties: [
                            new OA\Property(property: 'projects', type: 'integer', example: 5),
                            new OA\Property(property: 'used', type: 'integer', example: 3),
                        ]),
                        new OA\Property(property: 'withoutBoard', type: 'object', required: ['projects', 'used'], properties: [
                            new OA\Property(property: 'projects', type: 'integer', example: 9),
                            new OA\Property(property: 'used', type: 'integer', example: 2),
                        ]),
                    ]),
                    new OA\Property(property: 'goals', type: 'object', required: ['undoneBelow', 'acceptedAbove'], properties: [
                        new OA\Property(property: 'undoneBelow', type: 'integer', example: 10, description: 'Percent'),
                        new OA\Property(property: 'acceptedAbove', type: 'integer', example: 60, description: 'Percent'),
                    ]),
                ]
            )),
            new OA\Response(response: 401, description: 'Not authenticated'),
            new OA\Response(response: 403, description: 'Not an administrator'),
        ]
    )]
    public function numbers(Request $request): JsonResponse
    {
        $period = AdminUsageService::periodOrDefault($request->query->get('period'));

        return $this->json(['success' => true, 'period' => $period, ...$this->usage->numbers(AdminUsageService::sinceFor($period))]);
    }
}
