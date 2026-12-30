<?php

declare(strict_types=1);

namespace App\Service\SavedTask;

use App\Entity\Agent;
use App\Entity\Prompt;
use App\Entity\SavedTask;
use App\Entity\SavedTaskRun;
use App\Repository\AgentRepository;
use App\Repository\PromptRepository;
use App\Repository\SavedTaskRunRepository;
use App\Service\Agent\AgentTriggerTasks;
use App\Service\Multitask\Plan\Capability;
use App\Service\SavedTask\Graph\SavedTaskSummary;

final readonly class SavedTaskSerializer
{
    /**
     * The card shows the start of the instruction so users can tell WHAT runs
     * without opening the prompt. Kept short enough for a single card line.
     */
    private const PREVIEW_LENGTH = 60;

    public function __construct(
        private SavedTaskSummary $summary,
        private PromptRepository $prompts,
        private AgentRepository $agents,
        private ?SavedTaskRunRepository $runs = null,
        private SavedTaskDelivery $delivery = new SavedTaskDelivery(),
    ) {
    }

    /**
     * @param string|null $revealWebhookSecret a freshly minted HMAC secret, shown on
     *                                         this one response only — never stored output
     *
     * @return array<string, mixed>
     */
    public function task(SavedTask $task, ?string $revealWebhookSecret = null): array
    {
        $summary = $this->summary->describe($task);
        // The same rule leaves the task of a stopped agent out when it is due
        // ({@see \App\Repository\SavedTaskRepository::findDueScheduled()}):
        // the agent on the task's prompt, of the same owner.
        $agent = $this->agents->findByPromptIdAndOwner($task->getPromptId(), $task->getOwnerId());

        $data = [
            'id' => $task->getId(),
            'promptId' => $task->getPromptId(),
            'name' => $task->getName(),
            'enabled' => $task->isEnabled(),
            'triggerType' => $task->getTriggerType(),
            'triggerConfig' => $this->publicTriggerConfig($task),
            'graph' => $this->publicGraph($task->getGraph()),
            'allowUnattended' => $task->allowsUnattended(),
            'chatId' => $task->getChatId(),
            'nextRunAt' => $task->getNextRunAt()?->format(\DateTimeInterface::ATOM),
            'lastRunAt' => $task->getLastRunAt()?->format(\DateTimeInterface::ATOM),
            'consecutiveFailures' => $task->getConsecutiveFailures(),
            'autoPaused' => $task->isAutoPaused(),
            'stoppedAgent' => true === $agent?->isStopped() ? $agent->getStatus() : null,
            'agent' => $this->agentOfTrigger($agent, $task),
            'summary' => $summary,
            'delivery' => $this->delivery->summaryCode($task),
            'instructionPreview' => $this->instructionPreview($task),
            'waitingApprovalCount' => $this->waitingApprovalCount($task),
        ];
        if (null !== $revealWebhookSecret && '' !== $revealWebhookSecret) {
            $data['webhookSecret'] = $revealWebhookSecret;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function run(SavedTaskRun $run): array
    {
        return [
            'id' => $run->getId(),
            'status' => $run->getStatus(),
            'trigger' => $run->getTrigger(),
            'messageId' => $run->getMessageId(),
            'planSnapshot' => $run->getPlanSnapshot(),
            'error' => $run->getError(),
            'started' => $run->getStarted()?->format(\DateTimeInterface::ATOM),
            'finished' => $run->getFinished()?->format(\DateTimeInterface::ATOM),
            'created' => $run->getCreated(),
            'waitingNode' => $run->getWaitingNode(),
        ];
    }

    /**
     * Never expose HMAC secrets. The webhook URL is reconstructed by the client
     * from the public token. Clients read an object or null, so a row that still
     * holds the empty JSON list `[]` goes out as null.
     *
     * @return array<string, mixed>|null
     */
    private function publicTriggerConfig(SavedTask $task): ?array
    {
        $config = $task->getTriggerConfig();
        if (null === $config) {
            return null;
        }
        $hasSecret = is_string($config['hmacSecret'] ?? null) && '' !== $config['hmacSecret'];
        unset($config['hmacSecret']);
        if (SavedTask::TRIGGER_WEBHOOK === $task->getTriggerType()) {
            $config['hmacConfigured'] = $hasSecret;
        }

        return [] === $config ? null : $config;
    }

    /**
     * An outbound step's shared secret never leaves the server. The editor sees
     * `secretConfigured` and sends the step back without a secret to keep it.
     *
     * @param array<string, mixed>|null $graph
     *
     * @return array<string, mixed>|null
     */
    private function publicGraph(?array $graph): ?array
    {
        if (null === $graph || !is_array($graph['nodes'] ?? null)) {
            return $graph;
        }
        foreach ($graph['nodes'] as $i => $node) {
            if (!is_array($node) || Capability::OutboundWebhook->value !== ($node['capability'] ?? null)) {
                continue;
            }
            $params = is_array($node['params'] ?? null) ? $node['params'] : [];
            $secret = $params['secret'] ?? null;
            unset($params['secret']);
            $params['secretConfigured'] = is_string($secret) && '' !== $secret;
            $graph['nodes'][$i]['params'] = $params;
        }

        return $graph;
    }

    /**
     * The agent whose schedule or mail rule the task carries out. Null for a
     * task of a person's own.
     *
     * @return array{id: int, name: string, hasTrigger: bool}|null
     */
    private function agentOfTrigger(?Agent $agent, SavedTask $task): ?array
    {
        $triggerId = null === $agent ? null : AgentTriggerTasks::triggerId($agent, $task);
        if (null === $agent || null === $triggerId) {
            return null;
        }

        return [
            'id' => (int) $agent->getId(),
            'name' => $agent->getName(),
            'hasTrigger' => null !== AgentTriggerTasks::inDraft($agent, $triggerId),
        ];
    }

    private function instructionPreview(SavedTask $task): ?string
    {
        $prompt = $this->prompts->find($task->getPromptId());
        if (!$prompt instanceof Prompt) {
            return null;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', SavedTaskInstruction::forRun($task, $prompt, '', SavedTask::TRIGGER_MANUAL)));
        if ('' === $text) {
            return null;
        }
        if (mb_strlen($text) <= self::PREVIEW_LENGTH) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::PREVIEW_LENGTH)).'…';
    }

    private function waitingApprovalCount(SavedTask $task): int
    {
        $taskId = $task->getId();
        if (null === $taskId || null === $this->runs) {
            return 0;
        }

        $waiting = array_filter(
            $this->runs->findWaitingForTask($taskId),
            static fn (SavedTaskRun $run): bool => !self::waitsOnResearch($run),
        );

        return count($waiting);
    }

    /** A research step pauses the run too, but nobody has to approve anything. */
    private static function waitsOnResearch(SavedTaskRun $run): bool
    {
        $snapshot = $run->getPlanSnapshot() ?? [];
        $cards = is_array($snapshot['cards'] ?? null) ? $snapshot['cards'] : [];
        foreach ($cards as $card) {
            if (is_array($card)
                && $run->getWaitingNode() === ($card['nodeId'] ?? null)
                && Capability::Research->value === ($card['capability'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
