<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Assistant;

use App\Entity\User;
use App\Exception\ApiKeyPlanRequiredException;
use App\Service\Billing\PremiumFeatureGate;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Office\Assistant\EditorAssistant;
use App\Service\Office\Assistant\EditorAssistantKey;
use App\Service\Office\Assistant\EditorAssistantModels;
use App\Service\Office\Wopi\OfficeEditorConfig;
use PHPUnit\Framework\TestCase;

final class EditorAssistantTest extends TestCase
{
    private bool $switchedOn = true;
    private bool $planHasKeys = true;
    private ?string $key = 'sk_editor';
    private ?string $chatModel = 'glm-5';
    private ?string $imageModel = 'painter-1';

    public function testCollaboraIsToldTheGatewayTheKeyAndTheModels(): void
    {
        self::assertTrue($this->assistant()->isOffered($this->user()));
        self::assertSame(['UserPrivateInfo' => [
            'AIProviderURL' => 'http://backend:80',
            'AIProviderAPIKey' => 'sk_editor',
            'AIProviderModel' => 'glm-5',
            'AIImageProviderURL' => 'http://backend:80',
            'AIImageProviderAPIKey' => 'sk_editor',
            'AIImageModel' => 'painter-1',
            'AIImageSize' => '1024x1024',
        ]], $this->assistant()->settings($this->user()));
    }

    public function testWithoutAModelForPicturesOnlyThePicturesAreMissing(): void
    {
        $this->imageModel = null;

        self::assertSame(['AIProviderURL', 'AIProviderAPIKey', 'AIProviderModel'], array_keys($this->assistant()->settings($this->user())['UserPrivateInfo'] ?? []));
    }

    public function testAPausedKeyLeavesTheAssistantOut(): void
    {
        $this->key = null;

        self::assertSame([], $this->assistant()->settings($this->user()));
    }

    public function testNoKeyIsMadeWhenNoModelFits(): void
    {
        $this->chatModel = null;

        self::assertSame([], $this->assistant(keyAsked: false)->settings($this->user()));
    }

    /** The switch counts when a document is opened and again when the editor asks, up to an hour later. */
    public function testTheSwitchTurnsItOffForEverybody(): void
    {
        $this->switchedOn = false;
        $assistant = $this->assistant(keyAsked: false);

        self::assertFalse($assistant->isOffered($this->user()));
        self::assertSame([], $assistant->settings($this->user()));
    }

    public function testAPlanWithoutApiKeysHasNoAssistant(): void
    {
        $this->planHasKeys = false;

        self::assertFalse($this->assistant(keyAsked: false)->isOffered($this->user()));
    }

    private function assistant(?bool $keyAsked = null): EditorAssistant
    {
        $switches = $this->createStub(DocumentToolsConfig::class);
        $switches->method('isEditorAssistantEnabled')->willReturn($this->switchedOn);
        $premium = $this->createStub(PremiumFeatureGate::class);
        if (!$this->planHasKeys) {
            $premium->method('assertApiKeysAllowed')->willThrowException(new ApiKeyPlanRequiredException());
        }
        if (false === $keyAsked) {
            $keys = $this->createMock(EditorAssistantKey::class);
            $keys->expects($this->never())->method('of');
        } else {
            $keys = $this->createStub(EditorAssistantKey::class);
            $keys->method('of')->willReturn($this->key);
        }
        $models = $this->createStub(EditorAssistantModels::class);
        $models->method('chat')->willReturn($this->chatModel);
        $models->method('image')->willReturn($this->imageModel);

        return new EditorAssistant($switches, $premium, $keys, $models, new OfficeEditorConfig('https://office.example.com', 'http://backend:80/', '', 'https://app.example.com'));
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(4);

        return $user;
    }
}
