<?php

declare(strict_types=1);

namespace App\Service\Office\Assistant;

use App\Entity\User;
use App\Exception\ApiKeyPlanRequiredException;
use App\Service\Api\OpenAiImageGenerationRequest;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Office\Wopi\OfficeEditorConfig;

/**
 * Synaplan as the AI in Collabora's sidebar, for the documents Synaplan opens.
 *
 * Collabora talks to any OpenAI compatible address. Which one, with which key
 * and model, it takes from the answer about the file (`UserPrivateInfo`), so
 * nobody has to enter anything. Collabora's own switch `ai.enabled` has to be
 * on as well; without it these values do nothing there.
 *
 * The key travels to the browser of the person, in the editor's page. So it is
 * given out only for a document that person opened in their own signed-in
 * session ({@see isOffered()}), and it opens the models and nothing else
 * ({@see \App\Security\ApiKeyScope::OFFICE_ASSISTANT}).
 */
final readonly class EditorAssistant
{
    public function __construct(
        private DocumentToolsConfig $switches,
        private PremiumFeatureGate $premium,
        private EditorAssistantKey $keys,
        private EditorAssistantModels $models,
        private OfficeEditorConfig $editor,
    ) {
    }

    /** Whether the account may have the assistant. An account that may hold no API key gets none here either. */
    public function isOffered(User $user): bool
    {
        if (!$this->switches->isEditorAssistantEnabled($user->getId())) {
            return false;
        }
        try {
            $this->premium->assertApiKeysAllowed($user);
        } catch (ApiKeyPlanRequiredException) {
            return false;
        }

        return true;
    }

    /**
     * What Collabora has to know, as it stands in CheckFileInfo. Nothing when
     * no model fits or the person paused the key: the document opens either way.
     *
     * @return array{UserPrivateInfo?: array<string, string>}
     */
    public function settings(User $user): array
    {
        $userId = (int) $user->getId();
        $model = $this->switches->isEditorAssistantEnabled($userId) ? $this->models->chat($userId) : null;
        $key = null === $model ? null : $this->keys->of($user);
        if (null === $key) {
            return [];
        }
        $address = $this->editor->gatewayUrl();
        $settings = [
            'AIProviderURL' => $address,
            'AIProviderAPIKey' => $key,
            'AIProviderModel' => $model,
        ];
        $imageModel = $this->models->image($userId);
        if (null !== $imageModel) {
            $settings += [
                'AIImageProviderURL' => $address,
                'AIImageProviderAPIKey' => $key,
                'AIImageModel' => $imageModel,
                'AIImageSize' => OpenAiImageGenerationRequest::DEFAULT_SIZE,
            ];
        }

        return ['UserPrivateInfo' => $settings];
    }
}
