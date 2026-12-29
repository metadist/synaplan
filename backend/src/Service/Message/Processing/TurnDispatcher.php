<?php

declare(strict_types=1);

namespace App\Service\Message\Processing;

use App\Entity\Message;
use App\Service\Chat\Loop\ChatLoopGate;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Message\Chat\FreshInfoRequest;
use App\Service\Message\Handler\MessageHandlerInterface;
use App\Service\Message\InferenceRouter;
use App\Service\ModelConfigService;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\TaskPlanExecutor;
use App\Service\Multitask\TaskPlanner;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Project\ProjectTurnContext;
use Psr\Log\LoggerInterface;

/**
 * Hands a classified turn to its handler: the task plan executor when
 * multi-task routing is on and the turn is not on the loop, else the router.
 */
final readonly class TurnDispatcher
{
    /** Classification key of a Saved Task run: the id of the agent its turn ran for. */
    public const SAVED_TASK_AGENT = 'saved_task_agent_id';

    public function __construct(
        private InferenceRouter $router,
        private TaskPlanExecutor $taskPlanExecutor,
        private TaskPlanner $taskPlanner,
        private TaskPlanStore $taskPlanStore,
        private MultitaskRoutingConfig $multitaskConfig,
        private ModelConfigService $modelConfigService,
        private LoggerInterface $logger,
        private ?ChatLoopGate $loop = null,
    ) {
    }

    /** The `generating` status, naming the user's chat model. */
    public function announce(Message $message, TurnStatus $status): void
    {
        $chatModelId = $this->modelConfigService->getDefaultModel('CHAT', Message::personOf($message));
        $status->report('generating', 'Generating response...', [
            'model_id' => $chatModelId,
            'provider' => $chatModelId ? $this->modelConfigService->getProviderForModel($chatModelId) : null,
            'model_name' => $chatModelId ? $this->modelConfigService->getModelName($chatModelId) : null,
        ]);
    }

    /**
     * @param array<int, Message|array{role: string, content: string}> $history
     * @param array<string, mixed>                                     $classification
     * @param array<string, mixed>                                     $options        forwarded as-is: the DAG runners
     *                                                                                 need track_id / node_id to bind async jobs
     *
     * @return array<string, mixed>
     */
    public function dispatchBuffered(Message $message, array $history, array $classification, ?callable $statusCallback, array $options): array
    {
        return $this->isMultitaskRoutingEnabled($message)
            ? $this->taskPlanExecutor->execute($message, $history, $classification, $statusCallback, $options)
            : $this->router->route($message, $history, $classification, $statusCallback, $options);
    }

    /**
     * @param array<int, Message|array{role: string, content: string}> $history
     * @param array<string, mixed>                                     $classification
     * @param array<string, mixed>                                     $options
     *
     * @return array<string, mixed>
     */
    public function dispatchStreamed(Message $message, array $history, array $classification, callable $streamCallback, ?callable $statusCallback, array $options): array
    {
        // The rest of a cut-off answer is one chat reply: it is never planned.
        return empty($options[TurnHistoryLoader::IS_CONTINUATION]) && $this->isMultitaskRoutingEnabled($message) && true !== $this->loop?->forTurn($message, $options, $classification)
            ? $this->taskPlanExecutor->executeStream($message, $history, $classification, $streamCallback, $statusCallback, $options)
            : $this->router->routeStream($message, $history, $classification, $streamCallback, $statusCallback, $options);
    }

    /**
     * The classification as the loop answers it: a turn with files is a
     * chat turn there. Every other turn keeps its classification.
     *
     * @param array<string, mixed> $classification
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function forTheLoop(Message $message, array $classification, array $options): array
    {
        return $this->loop?->classified($message, $options, $classification) ?? $classification;
    }

    /**
     * Whether the handler's result reaches the processor as the handler
     * returned it. The task-plan executor folds node results into a plan, so
     * a handler's request to dispatch again ({@see FreshInfoRequest}) can
     * only be honoured on the direct route.
     *
     * A chat in a project holds its automatic search back until the model
     * has seen the files, so there the request is its only way to the web.
     * Such a turn counts as direct when the sorter voted it single-step: the
     * executor then skips the plan and returns the handler's result as it
     * is. A turn that is planned after all loses the option at its nodes
     * ({@see \App\Service\Multitask\Execution\NodeContext}).
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $classification
     */
    public function returnsHandlerResult(Message $message, array $options = [], array $classification = []): bool
    {
        if (!$this->isMultitaskRoutingEnabled($message)) {
            return true;
        }

        return true === ($options[ProjectTurnContext::TURN_OPTION] ?? false) && false === ($classification['multi_step'] ?? null);
    }

    /**
     * Fold a handler's {@see MessageHandlerInterface::EFFECTIVE_CLASSIFICATION_KEY}
     * report into the classification the caller persists. When a handler
     * answered under a different route than it was dispatched with (a
     * misrouted "audio" request answered as chat), the stored turn must
     * describe that answer, or "Again" re-runs media that was never made.
     *
     * @param array<string, mixed> $classification
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    public function applyEffectiveClassification(array $classification, array $response): array
    {
        $effective = $response['metadata'][MessageHandlerInterface::EFFECTIVE_CLASSIFICATION_KEY] ?? null;
        if (!is_array($effective) || [] === $effective) {
            return $classification;
        }

        foreach ($effective as $key => $value) {
            if (null === $value) {
                unset($classification[$key]);
                continue;
            }
            $classification[$key] = $value;
        }

        $this->logger->info('MessageProcessor: handler reported an effective classification', [
            'topic' => $classification['topic'] ?? null,
            'intent' => $classification['intent'] ?? null,
            'rerouted_from' => $classification['rerouted_from'] ?? null,
        ]);

        return $classification;
    }

    /**
     * Mark a Saved Task run whichever branch classified it: the task id lets
     * the executor replay the task's pinned steps instead of re-planning.
     *
     * The agent of the run rides along ({@see SAVED_TASK_AGENT}). The options
     * name it only while it applies ({@see TurnClassificationResolver::pinAgent()}),
     * and a turn on the agent's own Task Prompt skips the classifier, so its
     * classification names no agent anywhere else.
     *
     * @param array<string, mixed> $classification
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public static function tagSavedTaskRun(array $classification, array $options): array
    {
        $taskId = $options['saved_task_id'] ?? null;
        if (is_int($taskId) && $taskId > 0) {
            $classification['saved_task_id'] = $taskId;
            $agentId = $options['agentId'] ?? null;
            if (is_numeric($agentId) && (int) $agentId > 0) {
                $classification[self::SAVED_TASK_AGENT] = (int) $agentId;
            }
        }

        return $classification;
    }

    /**
     * Shadow mode: plan the turn and persist the plan for analysis without
     * executing it. Inert unless MULTITASK_SHADOW_MODE is on; best effort, so
     * it can never affect the turn. Skipped for slash hints (no billable
     * planning call) and transient messages (nothing to persist against).
     *
     * @param array<int, Message|array{role: string, content: string}> $history
     * @param array<string, mixed>                                     $classification
     */
    public function shadowPlan(Message $message, array $history, ?PerfTimer $perfTimer, array $classification): void
    {
        try {
            if (!$this->multitaskConfig->isShadowMode() || !empty($classification['slash_hint']) || null === $message->getId()) {
                return;
            }

            $userId = $this->modelConfigService->getEffectiveUserIdForMessage($message);
            $perfTimer?->start('plan_shadow');
            try {
                $result = $this->taskPlanner->plan($message, $history, $userId);
            } finally {
                $perfTimer?->stop('plan_shadow');
            }

            $messageId = $message->getId();
            $this->taskPlanStore->persist($messageId, $result->plan, $result->modelId);

            $this->logger->info('MessageProcessor: shadow task plan generated', [
                'message_id' => $messageId,
                'fallback' => $result->fallback,
                'node_count' => count($result->plan->nodes),
                'capabilities' => array_map(static fn ($n) => $n->capability->value, $result->plan->nodes),
                'plan_model_id' => $result->modelId,
                'validation_errors' => $result->errors,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('MessageProcessor: shadow task planning failed (ignored)', [
                'message_id' => $message->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Resolved for the effective user (email / WhatsApp remapping parity);
     * false on any lookup error, so a glitch never breaks a turn.
     */
    private function isMultitaskRoutingEnabled(Message $message): bool
    {
        try {
            return $this->multitaskConfig->isRoutingEnabled($this->modelConfigService->getEffectiveUserIdForMessage($message));
        } catch (\Throwable $e) {
            $this->logger->warning('MessageProcessor: routing-flag lookup failed, using legacy path', [
                'message_id' => $message->getId(),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
