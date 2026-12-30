<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\Prompt;
use App\Entity\User;
use App\Repository\AgentRepository;
use App\Repository\AgentVersionRepository;
use App\Repository\PromptRepository;
use App\Service\Agent\Definition\AgentDefinitionValidator;
use App\Service\Agent\Exception\AgentNothingChangedException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AgentPublisher
{
    public function __construct(
        private AgentDefinitionValidator $validator,
        private AgentVersionRepository $versions,
        private AgentRepository $agents,
        private PromptRepository $prompts,
        private EntityManagerInterface $em,
        private ?AgentTriggerMaterializer $materializer = null,
        private ?AgentTriggerTasks $tasks = null,
    ) {
    }

    public function publish(Agent $agent, User $actor, string $changelog): AgentVersion
    {
        $agentId = $agent->getId();
        if (null === $agentId) {
            throw new \InvalidArgumentException('Agent must be persisted before publish');
        }

        $definition = $this->validator->validate($agent->getDraft());
        $promptText = $this->instructionText($agent->getPromptId());
        $payload = $definition->toArray();

        $latest = $this->versions->findLatest($agentId);
        if (null !== $latest && $this->identical($agent, $latest, $payload, $promptText)) {
            throw AgentNothingChangedException::identical();
        }

        $version = new AgentVersion(
            $agentId,
            $this->versions->nextVersionNumber($agentId),
            $payload,
            $promptText,
            (int) $actor->getId(),
            '' === trim($changelog) ? null : trim($changelog),
        );

        $this->em->wrapInTransaction(function () use ($agent, $version): void {
            $this->versions->save($version);
            $versionId = $version->getId();
            if (null === $versionId) {
                throw new \RuntimeException('Failed to persist assistant version');
            }
            $agent->setPublishedVersionId($versionId);
            if (!$agent->isPaused()) {
                $agent->setStatus(Agent::STATUS_PUBLISHED);
            }
            $this->agents->save($agent);
        });

        $this->materializer?->sync($agent);

        return $version;
    }

    /** Whether a publish makes a new version. One without a change is refused and leaves the tasks as they are. */
    public function wouldChange(Agent $agent): bool
    {
        $latest = $this->versions->findLatest((int) $agent->getId());

        return null === $latest || !$this->identical(
            $agent,
            $latest,
            $this->validator->validate($agent->getDraft())->toArray(),
            $this->instructionText($agent->getPromptId()),
        );
    }

    /**
     * What counts is what runs. After a task was deleted on the tasks page the
     * draft has its schedule off, and there is nothing left to publish; turned
     * on again it equals the version, and only a publish makes the task again.
     *
     * @param array<string, mixed> $payload
     */
    private function identical(Agent $agent, AgentVersion $latest, array $payload, string $promptText): bool
    {
        $definition = $latest->getDefinition();

        return $latest->getPromptText() === $promptText
            && ($this->tasks?->inEffect($agent, $definition) ?? $definition) === $payload;
    }

    private function instructionText(int $promptId): string
    {
        $prompt = $this->prompts->find($promptId);
        if ($prompt instanceof Prompt && '' !== trim($prompt->getPrompt())) {
            return $prompt->getPrompt();
        }

        return AgentService::DEFAULT_INSTRUCTION;
    }
}
