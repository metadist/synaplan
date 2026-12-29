<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\RevectorizeRun;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Repository\RevectorizeRunRepository;
use App\Service\Embedding\EmbeddingCostEstimator;
use App\Service\Embedding\EmbeddingMetadataService;
use App\Service\Embedding\EmbeddingModelChangeGuard;
use App\Service\Embedding\EmbeddingModelSwitch;
use App\Service\Embedding\Exception\EmbeddingSwitchRefusedException;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin endpoints for the SafeModelChange (embedding model switch) flow.
 *
 * Endpoints:
 *   GET  /api/v1/admin/embedding/status                ─ current model, can-change, active run
 *   GET  /api/v1/admin/embedding/cost-estimate?to=…    ─ pre-flight cost estimate per scope
 *   POST /api/v1/admin/embedding/switch                ─ switch + queue ReVectorize job
 *   GET  /api/v1/admin/embedding/runs                  ─ recent re-index history
 *   GET  /api/v1/admin/embedding/runs/{id}             ─ live status of a single run
 *
 * SECURITY: All endpoints require ROLE_ADMIN. Free / Premium gating via
 * EmbeddingModelChangeGuard is still enforced inside the switch handler
 * — admins are always considered "paid", but the same guard runs from
 * the ConfigController's user-scope save flow where it does block.
 */
#[Route('/api/v1/admin/embedding')]
#[IsGranted('ROLE_ADMIN', message: 'Admin access required')]
#[OA\Tag(name: 'Admin Embedding')]
final class AdminEmbeddingController extends AbstractController
{
    public function __construct(
        private readonly EmbeddingMetadataService $embeddingMetadata,
        private readonly EmbeddingCostEstimator $costEstimator,
        private readonly EmbeddingModelChangeGuard $changeGuard,
        private readonly RevectorizeRunRepository $runRepository,
        private readonly ModelRepository $modelRepository,
        private readonly EmbeddingModelSwitch $modelSwitch,
    ) {
    }

    #[Route('/status', name: 'admin_embedding_status', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/embedding/status',
        summary: 'SafeModelChange status snapshot (admin only)',
        description: 'Returns the active embedding model, whether the current user may switch, the most recent run for any scope, and any currently active (queued/running) run.',
        security: [['Bearer' => []]],
        tags: ['Admin Embedding']
    )]
    #[OA\Response(response: 200, description: 'Status snapshot', content: new OA\JsonContent(type: 'object'))]
    public function status(#[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $current = $this->embeddingMetadata->getCurrentModel();
        $guard = $this->changeGuard->getStatus($user);
        $active = $this->runRepository->findActive();
        $latest = $this->runRepository->findLatestForScope(RevectorizeRun::SCOPE_ALL);

        return $this->json([
            'success' => true,
            'currentModel' => [
                'modelId' => $current['model_id'],
                'provider' => $current['provider'],
                'model' => $current['model'],
                'vectorDim' => $current['vector_dim'],
            ],
            'guard' => $guard,
            'activeRun' => null !== $active ? $this->serializeRun($active) : null,
            'latestRun' => null !== $latest ? $this->serializeRun($latest) : null,
        ]);
    }

    #[Route('/cost-estimate', name: 'admin_embedding_cost_estimate', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/embedding/cost-estimate',
        summary: 'Pre-flight cost estimate for an embedding-model switch',
        description: 'Returns per-scope chunk and token counts plus an estimated USD cost using the static pricing table. Severity (info/warning/critical) drives the UI confirmation flow.',
        security: [['Bearer' => []]],
        tags: ['Admin Embedding']
    )]
    #[OA\Parameter(name: 'to', in: 'query', required: true, schema: new OA\Schema(type: 'integer'))]
    #[OA\Response(response: 200, description: 'Cost estimate', content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 400, description: 'Missing or invalid model id')]
    public function costEstimate(Request $request): JsonResponse
    {
        $toModelId = (int) $request->query->get('to', '0');
        if ($toModelId <= 0) {
            return $this->json(['error' => 'Invalid query parameter: to'], Response::HTTP_BAD_REQUEST);
        }

        $model = $this->modelRepository->find($toModelId);
        if (!$model) {
            return $this->json(['error' => 'Model not found'], Response::HTTP_NOT_FOUND);
        }

        $estimate = $this->costEstimator->estimateChange($toModelId);

        return $this->json(['success' => true] + $estimate);
    }

    #[Route('/switch', name: 'admin_embedding_switch', methods: ['POST'])]
    #[OA\Post(
        path: '/api/v1/admin/embedding/switch',
        summary: 'Switch the active VECTORIZE model and queue a re-vectorize run',
        description: 'Atomically updates BCONFIG[DEFAULTMODEL.VECTORIZE], creates a BREVECTORIZE_RUNS row, and dispatches a ReVectorizeMessage to the async_index queue. Returns the run id so the UI can poll for progress.',
        security: [['Bearer' => []]],
        tags: ['Admin Embedding'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['toModelId'],
                properties: [
                    new OA\Property(property: 'toModelId', type: 'integer'),
                    new OA\Property(property: 'scope', type: 'string', enum: ['documents', 'memories', 'all'], example: 'documents'),
                    new OA\Property(property: 'confirmCritical', type: 'boolean', description: 'Required when severity is critical (>10M tokens).'),
                ]
            )
        )
    )]
    #[OA\Response(response: 200, description: 'Switch queued', content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 400, description: 'Invalid request')]
    #[OA\Response(response: 403, description: 'Premium subscription required')]
    #[OA\Response(response: 409, description: 'Critical severity, active run, or other conflict')]
    #[OA\Response(response: 429, description: 'Cooldown active')]
    public function switch(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if (!$user) {
            return $this->json(['error' => 'Not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        $body = json_decode((string) $request->getContent(), true) ?: [];
        $toModelId = (int) ($body['toModelId'] ?? 0);
        $scope = (string) ($body['scope'] ?? RevectorizeRun::SCOPE_DOCUMENTS);
        $confirmCritical = (bool) ($body['confirmCritical'] ?? false);

        if ($toModelId <= 0) {
            return $this->json(['error' => 'Invalid field: toModelId'], Response::HTTP_BAD_REQUEST);
        }

        if (!in_array($scope, [
            RevectorizeRun::SCOPE_DOCUMENTS,
            RevectorizeRun::SCOPE_MEMORIES,
            RevectorizeRun::SCOPE_ALL,
        ], true)) {
            return $this->json(['error' => 'Invalid field: scope'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $started = $this->modelSwitch->start($user, $toModelId, $scope, $confirmCritical);
        } catch (EmbeddingSwitchRefusedException $refused) {
            $active = null === $refused->activeRun ? [] : ['activeRun' => $this->serializeRun($refused->activeRun)];

            return $this->json($refused->body + $active, $refused->status);
        }

        return $this->json([
            'success' => true,
            'runId' => $started['run']->getId(),
            'estimate' => $started['estimate'],
        ]);
    }

    #[Route('/runs', name: 'admin_embedding_runs', methods: ['GET'])]
    #[OA\Get(
        path: '/api/v1/admin/embedding/runs',
        summary: 'Recent re-vectorize run history (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin Embedding']
    )]
    #[OA\Response(response: 200, description: 'Run history', content: new OA\JsonContent(type: 'object'))]
    public function runs(): JsonResponse
    {
        $runs = $this->runRepository->findRecent(50);

        return $this->json([
            'success' => true,
            'runs' => array_map(fn (RevectorizeRun $r): array => $this->serializeRun($r), $runs),
        ]);
    }

    #[Route('/runs/{id}', name: 'admin_embedding_run_detail', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[OA\Get(
        path: '/api/v1/admin/embedding/runs/{id}',
        summary: 'Live status of a single re-vectorize run (admin only)',
        security: [['Bearer' => []]],
        tags: ['Admin Embedding']
    )]
    #[OA\Response(response: 200, description: 'Run detail', content: new OA\JsonContent(type: 'object'))]
    #[OA\Response(response: 404, description: 'Run not found')]
    public function runDetail(int $id): JsonResponse
    {
        $run = $this->runRepository->find($id);
        if (!$run) {
            return $this->json(['error' => 'Run not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'success' => true,
            'run' => $this->serializeRun($run),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRun(RevectorizeRun $run): array
    {
        return [
            'id' => $run->getId(),
            'userId' => $run->getUserId(),
            'scope' => $run->getScope(),
            'fromModelId' => $run->getModelFromId(),
            'toModelId' => $run->getModelToId(),
            'status' => $run->getStatus(),
            'severity' => $run->getSeverity(),
            'chunksTotal' => $run->getChunksTotal(),
            'chunksProcessed' => $run->getChunksProcessed(),
            'chunksFailed' => $run->getChunksFailed(),
            'tokensEstimated' => $run->getTokensEstimated(),
            'tokensProcessed' => $run->getTokensProcessed(),
            'costEstimatedUsd' => $run->getCostEstimatedUsd(),
            'costActualUsd' => $run->getCostActualUsd(),
            'startedAt' => $run->getStartedAt(),
            'finishedAt' => $run->getFinishedAt(),
            'created' => $run->getCreated(),
            'updated' => $run->getUpdated(),
            'error' => $run->getError(),
        ];
    }
}
