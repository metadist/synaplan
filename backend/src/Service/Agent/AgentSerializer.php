<?php

declare(strict_types=1);

namespace App\Service\Agent;

use App\Entity\Agent;
use App\Entity\AgentVersion;
use App\Entity\User;
use App\Service\Agent\Definition\AgentDefinitionValidator;
use App\Service\Agent\Exception\AgentDefinitionException;
use App\Service\AgentTemplate\AgentTemplateRef;

final class AgentSerializer
{
    public function __construct(
        private readonly AgentDefinitionValidator $definitions,
        private readonly AgentTriggerTasks $triggerTasks,
        private readonly AgentCardSummary $cardSummary = new AgentCardSummary(),
    ) {
    }

    /**
     * List row — never includes the draft JSON.
     *
     * @return array<string, mixed>
     */
    public function summary(Agent $agent): array
    {
        return [
            'id' => $agent->getId(),
            'slug' => $agent->getSlug(),
            'name' => $agent->getName(),
            'description' => $agent->getDescription(),
            'icon' => $agent->getIcon(),
            'status' => $agent->getStatus(),
            'updatedAt' => $agent->getUpdated(),
        ];
    }

    /**
     * Gallery card — never includes the draft JSON.
     *
     * `$visibleDefinition` is the definition the viewer is allowed to see:
     * the live draft for the owner, the published snapshot for everyone
     * else. Starter prompts are read from it, so a recipient never sees
     * text the owner is still editing.
     *
     * @param array<string, mixed>                   $visibleDefinition
     * @param array{type: string, name: string}|null $sharedVia
     *
     * @return array<string, mixed>
     */
    public function galleryCard(
        Agent $agent,
        array $visibleDefinition,
        string $ownerName,
        string $origin = 'mine',
        ?int $version = null,
        ?array $sharedVia = null,
        ?string $permission = null,
    ): array {
        $canEdit = 'mine' === $origin || in_array($permission, ['edit', 'manage'], true);
        $canStartChat = !$agent->isArchived() && !$agent->isPaused() && ('mine' === $origin || in_array($permission, ['use', 'edit', 'manage'], true));

        return [
            'id' => $agent->getId(),
            'slug' => $agent->getSlug(),
            'name' => $agent->getName(),
            'description' => $agent->getDescription(),
            'icon' => $agent->getIcon(),
            'status' => $agent->getStatus(),
            'origin' => $origin,
            'ownerName' => $ownerName,
            'version' => $version,
            'updatedAt' => $agent->getUpdated(),
            'starterPrompts' => $this->starterPrompts($visibleDefinition),
            'sharedVia' => $sharedVia,
            'canEdit' => $canEdit,
            'canStartChat' => $canStartChat,
            'canClone' => true,
            'templateId' => AgentTemplateRef::idFromSource($agent->getSource()),
            'summary' => $this->gallerySummary($agent, $visibleDefinition, $canEdit),
        ];
    }

    /**
     * Full owner / editor payload including the validated draft.
     *
     * @return array<string, mixed>
     */
    public function full(Agent $agent): array
    {
        return [
            'id' => $agent->getId(),
            'slug' => $agent->getSlug(),
            'name' => $agent->getName(),
            'description' => $agent->getDescription(),
            'icon' => $agent->getIcon(),
            'status' => $agent->getStatus(),
            'promptId' => $agent->getPromptId(),
            'parentId' => $agent->getParentId(),
            'source' => $agent->getSource(),
            'routable' => $agent->isRoutable(),
            'publishedVersionId' => $agent->getPublishedVersionId(),
            'draft' => $this->completeDefinition($agent->getDraft()),
            'createdAt' => $agent->getCreated(),
            'updatedAt' => $agent->getUpdated(),
        ];
    }

    /**
     * Reader payload — never the draft JSON.
     *
     * `$visibleDefinition` is the published snapshot (or, for the owner of an
     * unpublished assistant, the draft used only to expose `models.*`). The
     * rest of the draft is discarded.
     *
     * @param array<string, mixed>|null $visibleDefinition
     *
     * @return array<string, mixed>
     */
    public function publicView(Agent $agent, ?array $visibleDefinition = null): array
    {
        $full = $this->full($agent);
        if ($agent->hasPublishedVersion()) {
            unset($full['draft']);
        }
        $full['models'] = $this->readerModels($visibleDefinition ?? $agent->getDraft());

        return $full;
    }

    /**
     * Catalog keys a published recipe names. Null means "workspace default".
     *
     * @param array<string, mixed> $definition
     *
     * @return array{chat: ?string, vision: ?string, vectorize: ?string}
     */
    public function readerModels(array $definition): array
    {
        $models = $definition['models'] ?? [];
        if (!is_array($models)) {
            $models = [];
        }

        return [
            'chat' => $this->nullableCatalogKey($models['chat'] ?? null),
            'vision' => $this->nullableCatalogKey($models['vision'] ?? null),
            'vectorize' => $this->nullableCatalogKey($models['vectorize'] ?? null),
        ];
    }

    private function nullableCatalogKey(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return '' !== $trimmed ? $trimmed : null;
    }

    /**
     * Version list row — never the definition.
     *
     * @return array<string, mixed>
     */
    public function versionCard(AgentVersion $version, string $publisherName): array
    {
        return [
            'id' => $version->getId(),
            'version' => $version->getVersion(),
            'changelog' => $version->getChangelog(),
            'publishedByName' => $publisherName,
            'createdAt' => $version->getCreated(),
        ];
    }

    /**
     * Version detail for owner / edit — includes the snapshot.
     *
     * @return array<string, mixed>
     */
    public function versionDetail(AgentVersion $version, string $publisherName): array
    {
        return $this->versionCard($version, $publisherName) + [
            'definition' => $this->completeDefinition($version->getDefinition()),
            'promptText' => $version->getPromptText(),
        ];
    }

    public function displayName(User $user): string
    {
        $details = $user->getUserDetails();
        foreach (['full_name', 'first_name'] as $key) {
            $value = $details[$key] ?? null;
            if (is_string($value) && '' !== trim($value)) {
                return trim($value);
            }
        }

        return (string) $user->getMail();
    }

    /**
     * Stored documents predate keys the current contract requires.
     * Fill those from defaults so the client can open the assistant.
     * A document that no longer validates is returned unchanged.
     *
     * @param array<string, mixed> $definition
     *
     * @return array<string, mixed>
     */
    private function completeDefinition(array $definition): array
    {
        try {
            return $this->definitions->validate($definition)->toArray();
        } catch (AgentDefinitionException) {
            return $definition;
        }
    }

    /**
     * Why a saved task stopped is for those who may see the agent's triggers;
     * everybody else only learns what runs.
     *
     * Empty params must be a JSON object: the gallery schema rejects [].
     *
     * @param array<string, mixed> $definition
     *
     * @return array{key: string, params: object}
     */
    private function gallerySummary(Agent $agent, array $definition, bool $canEdit): array
    {
        $hasTriggers = [] !== ($definition['triggers']['schedules'] ?? []) || [] !== ($definition['triggers']['events'] ?? []);
        $tasks = $hasTriggers && $agent->isPublished() ? $this->triggerTasks->statuses($agent) : [];
        $summary = $this->cardSummary->describe($agent->getStatus(), $definition, $tasks);
        if (!$canEdit) {
            unset($summary['params']['task']);
        }

        return [
            'key' => $summary['key'],
            'params' => (object) $summary['params'],
        ];
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return list<string>
     */
    private function starterPrompts(array $definition): array
    {
        $behaviour = $definition['behaviour'] ?? null;
        if (!is_array($behaviour)) {
            return [];
        }
        $raw = $behaviour['starterPrompts'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $text = trim($item);
            if ('' === $text) {
                continue;
            }
            $out[] = $text;
            if (3 === count($out)) {
                break;
            }
        }

        return $out;
    }
}
