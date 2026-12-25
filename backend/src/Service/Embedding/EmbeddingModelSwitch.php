<?php

declare(strict_types=1);

namespace App\Service\Embedding;

use App\AI\Service\ProviderRegistry;
use App\Entity\RevectorizeRun;
use App\Entity\User;
use App\Message\ReVectorizeMessage;
use App\Repository\ModelRepository;
use App\Repository\RevectorizeRunRepository;
use App\Service\Embedding\Exception\CooldownActiveException;
use App\Service\Embedding\Exception\EmbeddingSwitchRefusedException;
use App\Service\Embedding\Exception\PremiumRequiredException;
use App\Service\ModelConfigService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Switches the embedding model and queues the run that re-vectorizes what
 * was stored with the old one. Every check that can refuse the switch runs
 * before anything is changed.
 */
final readonly class EmbeddingModelSwitch
{
    public function __construct(
        private ModelRepository $modelRepository,
        private ModelConfigService $modelConfigService,
        private ProviderRegistry $providerRegistry,
        private RevectorizeRunRepository $runRepository,
        private EmbeddingModelChangeGuard $changeGuard,
        private EmbeddingCostEstimator $costEstimator,
        private VectorizeBindingService $bindingService,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{run: RevectorizeRun, estimate: array<string, mixed>}
     *
     * @throws EmbeddingSwitchRefusedException when the switch may not start
     */
    public function start(User $user, int $toModelId, string $scope, bool $confirmCritical): array
    {
        if (!$this->modelRepository->find($toModelId)) {
            throw new EmbeddingSwitchRefusedException(Response::HTTP_NOT_FOUND, ['error' => 'Model not found']);
        }
        $this->assertProviderConfigured($toModelId);
        $this->assertNoRunInProgress();
        $this->assertUserMayChange($user, $scope);

        $estimate = $this->costEstimator->estimateChange($toModelId);
        if ('critical' === $estimate['severity'] && !$confirmCritical) {
            throw new EmbeddingSwitchRefusedException(Response::HTTP_CONFLICT, [
                'error' => 'confirmation_required',
                'message' => 'This switch is classified as critical. Re-send with confirmCritical=true.',
                'estimate' => $estimate,
            ]);
        }

        $fromModelId = $estimate['fromModelId'];

        // Persist the switch BEFORE dispatching the job so the worker
        // sees the new active model when it starts. Doing this in the
        // opposite order would mean fresh writes during the re-index
        // window land in the OLD vector space and immediately become
        // stale. If the run later fails, ReVectorizeMessageHandler
        // rolls this back to $fromModelId via VectorizeBindingService.
        $this->bindingService->setVectorizeModel($toModelId);

        $run = (new RevectorizeRun())
            ->setUserId($user->getId() ?? 0)
            ->setScope($scope)
            ->setModelFromId($fromModelId)
            ->setModelToId($toModelId)
            ->setStatus(RevectorizeRun::STATUS_QUEUED)
            ->setChunksTotal($estimate['totals']['chunks'])
            ->setTokensEstimated($estimate['totals']['tokensEstimated'])
            ->setCostEstimatedUsd((string) $estimate['totals']['costEstimatedUsd'])
            ->setSeverity($estimate['severity']);

        $this->runRepository->save($run);

        $this->messageBus->dispatch(new ReVectorizeMessage($run->getId() ?? 0));

        $this->logger->info('Admin: VECTORIZE model switched, re-vectorize queued', [
            'user_id' => $user->getId(),
            'from' => $fromModelId,
            'to' => $toModelId,
            'scope' => $scope,
            'run_id' => $run->getId(),
            'severity' => $estimate['severity'],
        ]);

        return ['run' => $run, 'estimate' => $estimate];
    }

    /**
     * Provider availability guard (#948).
     *
     * The target model's provider (Cloudflare, OpenAI, ...) must have a
     * configured API key, otherwise every embedding call will fail 401 and
     * the run completes with 0 processed / N failed, leaving BCONFIG stuck
     * on a broken model. Caught before BCONFIG is touched, so the admin
     * gets a 400 they can act on and no phantom "completed" run.
     *
     * A provider name that resolves to no registered embedding provider
     * (local Ollama variants whose registration depends on the environment)
     * is a soft signal and does not refuse the switch.
     */
    private function assertProviderConfigured(int $modelId): void
    {
        $providerName = $this->modelConfigService->getProviderForModel($modelId);
        if (null === $providerName || '' === $providerName) {
            return;
        }

        try {
            $provider = $this->providerRegistry->getEmbeddingProvider($providerName);
        } catch (\Throwable $e) {
            $this->logger->debug('Provider availability pre-flight skipped — not registered', [
                'provider' => $providerName,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($provider->isAvailable()) {
            return;
        }

        $this->logger->warning('Admin: embedding switch refused — provider not configured', [
            'provider' => $providerName,
            'model_id' => $modelId,
        ]);

        throw new EmbeddingSwitchRefusedException(Response::HTTP_BAD_REQUEST, [
            'error' => 'provider_not_configured',
            'message' => sprintf(
                'The provider "%s" is not configured (missing API key). Set the credentials in the admin panel before switching to this model.',
                $providerName,
            ),
            'provider' => $providerName,
        ]);
    }

    /**
     * Concurrent-run guard (#948).
     *
     * Admins bypass the per-scope cooldown by design (they run scripted
     * migrations during maintenance windows). That escape hatch let
     * back-to-back clicks dispatch overlapping reindex jobs whose results
     * overwrite each other. Refused while ANY run is queued or running, so
     * the operator has to wait for the previous one to settle.
     */
    private function assertNoRunInProgress(): void
    {
        $active = $this->runRepository->findActive();
        if (null !== $active) {
            throw new EmbeddingSwitchRefusedException(Response::HTTP_CONFLICT, [
                'error' => 'run_in_progress',
                'message' => 'A re-vectorize run is already in progress. Wait for it to finish before switching again.',
            ], $active);
        }
    }

    private function assertUserMayChange(User $user, string $scope): void
    {
        try {
            $this->changeGuard->assertCanChange($user, $scope);
        } catch (PremiumRequiredException $e) {
            throw new EmbeddingSwitchRefusedException(Response::HTTP_FORBIDDEN, [
                'error' => 'requires_premium',
                'message' => $e->getMessage(),
                'currentLevel' => $e->currentLevel,
            ]);
        } catch (CooldownActiveException $e) {
            throw new EmbeddingSwitchRefusedException(Response::HTTP_TOO_MANY_REQUESTS, [
                'error' => 'cooldown_active',
                'message' => $e->getMessage(),
                'cooldownEndsAt' => $e->cooldownEndsAt,
                'secondsRemaining' => $e->secondsRemaining,
            ]);
        }
    }
}
