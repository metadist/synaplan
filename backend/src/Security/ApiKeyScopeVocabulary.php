<?php

declare(strict_types=1);

namespace App\Security;

/**
 * The scopes a person or an admin may put on a key ({@see ApiKeyScope}).
 *
 * `freeapi` (the Demo plugin mints it), `widgets` (the WordPress issuer
 * mints it) and `legacy` (only the migration sets it) are not on the list:
 * nobody picks them by hand.
 */
final class ApiKeyScopeVocabulary
{
    /** @var list<string> */
    public const KNOWN = [
        ApiKeyScope::WILDCARD,
        ApiKeyScope::API,
        ApiKeyScope::MODELS,
        ApiKeyScope::OFFICE_ASSISTANT,
        ApiKeyScope::DESKTOP_MESSAGES,
        ApiKeyScope::DESKTOP_MCP,
        ApiKeyScope::DESKTOP_FILES,
        ApiKeyScope::DESKTOP_JOBS,
        ApiKeyScope::DESKTOP_ALL,
        ApiKeyScope::ADDIN_MESSAGES,
        ApiKeyScope::ADDIN_CHATS,
        ApiKeyScope::ADDIN_FILES,
        ApiKeyScope::ADDIN_RAG,
        ApiKeyScope::IAM_READ,
        ApiKeyScope::IAM_MANAGE,
        ApiKeyScope::AGENTS_ALL,
        ApiKeyScope::PLATFORM_CHAT,
        ApiKeyScope::PLATFORM_FILES,
        ApiKeyScope::PLATFORM_RAG,
        ApiKeyScope::PLATFORM_MEMORIES,
        ApiKeyScope::PLATFORM_WATCH,
        ApiKeyScope::COMPUTE_RUN,
        ApiKeyScope::AUDIO_TRANSCRIBE,
        ApiKeyScope::HUB_READ,
        ApiKeyScope::HUB_WRITE,
        ApiKeyScope::WEBHOOKS_ALL,
        ApiKeyScope::WEBHOOKS_EMAIL,
        ApiKeyScope::WEBHOOKS_WHATSAPP,
    ];

    /** The scopes a manual key gets when its owner picks nothing more. */
    public const DEFAULT_SCOPES = [ApiKeyScope::API];

    private function __construct()
    {
    }

    public static function isKnown(string $scope): bool
    {
        return \in_array($scope, self::KNOWN, true);
    }
}
