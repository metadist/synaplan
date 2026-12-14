<?php

declare(strict_types=1);

namespace App\Service\Model;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Entity\User;
use App\Repository\ModelRepository;
use App\Service\Iam\Policy\GroupPolicyService;
use App\Service\ModelConfigService;

/**
 * Capability-grouped selectable models for machine clients (Synaplan Desktop).
 *
 * Tag → group mapping follows the web pickers ({@see PickerCapabilities::forTag()})
 * but only the eight project-companion groups. {@see id} is the catalog key
 * `service:providerId:tag`, not the database BID.
 */
final readonly class CapabilityCatalog
{
    /**
     * Exact DEFAULTMODEL names the desktop Models panel maps to slots.
     *
     * @var list<string>
     */
    public const GROUPS = [
        'CHAT',
        'SOUND2TEXT',
        'TEXT2SOUND',
        'PIC2TEXT',
        'TEXT2PIC',
        'TEXT2VID',
        'VECTORIZE',
        'ANALYZE',
    ];

    /**
     * Platform index model Desktop locks the Embed slot to when the workspace
     * has no DEFAULTMODEL.VECTORIZE binding (or the catalog is built without
     * {@see ModelConfigService}). Keep in lockstep with
     * {@see \App\Seed\DefaultModelConfigSeeder} (`ollama:bge-m3:vectorize`).
     */
    public const PLATFORM_VECTORIZE_KEY = 'ollama:bge-m3:vectorize';

    public function __construct(
        private ModelRepository $modelRepository,
        private ChatReadinessService $chatReadiness,
        private ?GroupPolicyService $groupPolicyService = null,
        private ?ModelConfigService $modelConfigService = null,
    ) {
    }

    /**
     * @return array{object: 'catalog', capabilities: array<string, list<array<string, mixed>>>, defaults: array<string, string>}
     */
    public function forUser(User $user): array
    {
        $availability = $this->chatReadiness->providerAvailability();
        $models = $this->modelRepository->findBy(
            ['active' => 1],
            ['quality' => 'DESC', 'rating' => 'DESC']
        );

        $grouped = [];
        foreach (self::GROUPS as $group) {
            $grouped[$group] = [];
        }

        foreach ($models as $model) {
            if (1 !== $model->getSelectable()) {
                continue;
            }
            if ($model->isHiddenBecauseFree()) {
                continue;
            }
            if ('rerank' === strtolower($model->getTag())) {
                continue;
            }

            $tag = strtoupper($model->getTag());
            $groups = self::groupsForTag($tag, $model->getFeatures());
            if ([] === $groups) {
                continue;
            }

            ['available' => $available, 'reason' => $unavailableReason] = $this->chatReadiness->modelAvailability(
                $model->getService(),
                $model->getProviderId(),
                $availability,
            );

            $row = [
                'id' => $model->getId(),
                'service' => $model->getService(),
                'providerId' => $model->getProviderId(),
                'tag' => $tag,
                'name' => $model->getName(),
                'available' => $available,
                'unavailableReason' => $unavailableReason,
                'maxOutput' => $model->getMaxOutputTokens(),
                'facts' => DesktopModelFacts::of($model),
            ];

            foreach ($groups as $group) {
                $grouped[$group][] = $row;
            }
        }

        if (null !== $this->groupPolicyService) {
            foreach ($grouped as $capability => $rows) {
                $grouped[$capability] = $this->groupPolicyService->filterModelsByAllowList($user->getId(), $rows, $capability);
            }
        }

        $capabilities = [];
        foreach (self::GROUPS as $group) {
            $capabilities[$group] = array_map(
                static fn (array $row): array => self::toEntry($row),
                $grouped[$group],
            );
        }

        return [
            'object' => 'catalog',
            'capabilities' => $capabilities,
            'defaults' => $this->defaultsFor($user),
        ];
    }

    /**
     * Workspace DEFAULTMODEL catalog keys. VECTORIZE is always present so
     * Desktop can bind an unset Embed slot to the platform index model.
     *
     * @return array<string, string>
     */
    private function defaultsFor(User $user): array
    {
        $defaults = [
            'VECTORIZE' => self::PLATFORM_VECTORIZE_KEY,
        ];

        if (null === $this->modelConfigService) {
            return $defaults;
        }

        foreach (self::GROUPS as $group) {
            $modelId = $this->modelConfigService->getConfiguredDefaultModel($group, $user->getId());
            if (null === $modelId) {
                continue;
            }

            $model = $this->modelRepository->find($modelId);
            if (!$model instanceof Model) {
                continue;
            }

            $defaults[$group] = GroupPolicyService::catalogKey(
                $model->getService(),
                $model->getProviderId(),
                $model->getTag(),
            );
        }

        return $defaults;
    }

    /**
     * Same tag rules as the web config-models picker, limited to desktop groups.
     *
     * @param list<mixed> $features
     *
     * @return list<string>
     */
    public static function groupsForTag(string $tag, array $features = []): array
    {
        $tag = strtoupper($tag);

        return match ($tag) {
            'CHAT' => ['CHAT', 'ANALYZE'],
            'ANALYZE' => ['ANALYZE'],
            'VECTORIZE', 'EMBEDDING' => ['VECTORIZE'],
            'VISION', 'PIC2TEXT' => ['PIC2TEXT'],
            'IMAGE', 'TEXT2PIC' => ['TEXT2PIC'],
            'VIDEO', 'TEXT2VID' => self::isImageToVideo($features) ? [] : ['TEXT2VID'],
            'AUDIO', 'SOUND2TEXT', 'TRANSCRIPTION' => ['SOUND2TEXT'],
            'TTS', 'TEXT2SOUND' => ['TEXT2SOUND'],
            // Live speech-to-speech is not a desktop slot. An empty list keeps
            // the row out of chat, dictation and TTS.
            'VOICE2VOICE' => [],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed> the seven fields every client knows, plus the optional facts of {@see DesktopModelFacts}
     */
    private static function toEntry(array $row): array
    {
        $service = (string) ($row['service'] ?? '');
        $providerId = (string) ($row['providerId'] ?? '');
        $tag = (string) ($row['tag'] ?? '');

        $entry = [
            'id' => GroupPolicyService::catalogKey($service, $providerId, $tag),
            'providerId' => $providerId,
            'service' => strtolower($service),
            'name' => (string) ($row['name'] ?? ''),
            'available' => (bool) ($row['available'] ?? false),
            'unavailableReason' => isset($row['unavailableReason']) && is_string($row['unavailableReason'])
                ? $row['unavailableReason']
                : null,
        ];
        // Omitted when the model row has no output ceiling, so older clients
        // keep today's behaviour and Desktop falls back to 8,192.
        $maxOutput = $row['maxOutput'] ?? null;
        if (is_int($maxOutput) && $maxOutput > 0) {
            $entry['maxOutput'] = $maxOutput;
        }

        // Facts never replace a field above: an older client reads the same
        // entry it always did.
        $facts = $row['facts'] ?? [];

        return is_array($facts) ? $entry + $facts : $entry;
    }

    /**
     * @param list<mixed> $features
     */
    private static function isImageToVideo(array $features): bool
    {
        return in_array('image2video', $features, true);
    }
}
