<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Entity\Widget;
use App\Repository\WidgetRepository;
use App\Service\Widget\WidgetTestAccess;
use App\Service\Widget\WidgetTestSessionCleanup;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Ends a widget test from the dashboard and deletes what it stored.
 */
#[Route('/api/v1/widgets/{widgetId}/test-sessions', name: 'api_widget_test_sessions_')]
#[OA\Tag(name: 'Widget Sessions')]
final class WidgetTestSessionController extends AbstractController
{
    public function __construct(
        private readonly WidgetRepository $widgets,
        private readonly WidgetTestAccess $testAccess,
        private readonly WidgetTestSessionCleanup $cleanup,
    ) {
    }

    #[Route('/{sessionId}', name: 'end', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/v1/widgets/{widgetId}/test-sessions/{sessionId}',
        summary: 'End a widget test and delete its chat, messages and uploaded files',
        description: 'Reaches test sessions only, never the session of a visitor. Can be repeated.',
        security: [['Bearer' => []]],
        tags: ['Widget Sessions']
    )]
    #[OA\Parameter(name: 'widgetId', in: 'path', required: true, schema: new OA\Schema(type: 'string', example: 'wdg_abc123'))]
    #[OA\Parameter(name: 'sessionId', in: 'path', required: true, description: 'The id the test was opened with', schema: new OA\Schema(type: 'string', example: 'sess_3f2b8c1e-9a4d-4e7b-8c2a-1d5e6f7a8b9c'))]
    #[OA\Response(response: 200, description: 'Nothing of the test is stored any more', content: new OA\JsonContent(
        required: ['success', 'deleted'],
        properties: [
            new OA\Property(property: 'success', type: 'boolean', example: true),
            new OA\Property(property: 'deleted', type: 'boolean', description: 'False when the test had stored nothing', example: true),
        ]
    ))]
    #[OA\Response(response: 401, description: 'Not authenticated')]
    #[OA\Response(response: 403, description: 'Access denied')]
    #[OA\Response(response: 404, description: 'Widget not found')]
    public function end(string $widgetId, string $sessionId, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user instanceof User) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }
        $widget = $this->widgets->findByWidgetId($widgetId);
        if (!$widget instanceof Widget) {
            return $this->json(['error' => 'Widget not found'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->testAccess->mayTest($user, $widget)) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(['success' => true, 'deleted' => $this->cleanup->end($widget->getWidgetId(), $sessionId)]);
    }
}
