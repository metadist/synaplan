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
 * The key travels to the browser of the person, in the editor's page. So it
 * opens the models and nothing else
 * ({@see \App\Security\ApiKeyScope::OFFICE_ASSISTANT}), only the person's own
 * signed-in page makes it ({@see open()}), and it works only while that page
 * keeps a document open and the assistant is switched on
 * ({@see \App\Security\EditorKeyGate}).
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
     * For the signed-in page that opens a document or fetches the editor's next
     * access: whether the editor gets the assistant. This is the only place
     * that makes the key, and none is made while no model fits.
     */
    public function open(User $user): bool
    {
        return $this->isOffered($user)
            && null !== $this->models->chat((int) $user->getId())
            && $this->keys->open($user);
    }

    /**
     * What Collabora has to know, as it stands in CheckFileInfo. Nothing when
     * the account may not have the assistant any more, when the person paused
     * or deleted the key, or when no model fits: the document opens either way.
     *
     * The editor asks with an access token that is up to an hour old, so
     * everything is checked again here, and no key is made.
     *
     * @return array{UserPrivateInfo?: array<string, string>}
     */
    public function settings(User $user): array
    {
        $userId = (int) $user->getId();
        $key = $this->isOffered($user) ? $this->keys->current($user) : null;
        $model = null === $key ? null : $this->models->chat($userId);
        if (null === $key || null === $model) {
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
