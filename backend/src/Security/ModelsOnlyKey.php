<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiKey;
use Symfony\Component\HttpFoundation\Request;

/**
 * A key with {@see ApiKeyScope::MODELS} or {@see ApiKeyScope::OFFICE_ASSISTANT}:
 * it runs the models of the account and reaches nothing else through them. A
 * coding client gets the first when it signs in
 * ({@see \App\Service\CodingClient\CodingLoginKeys}), the assistant in the
 * office editor the second.
 *
 * The path alone does not hold that line. A chat completion may also name an
 * assistant, which carries a person's instructions, or ask for Synaplan's own
 * tools, which reach their connected services. So the gateway asks here
 * before it takes either. The one exception is the search the gateway adds for
 * the office editor where an administrator allows it
 * ({@see \App\Service\Office\Assistant\EditorKnowledge}).
 */
final class ModelsOnlyKey
{
    private const CHAT = '/v1/chat/completions';

    /** @var array<string, list<string>> scope => the paths it reaches */
    private const PATHS = [
        ApiKeyScope::MODELS => [self::CHAT, '/v1/models', '/v1/coding/config'],
        ApiKeyScope::OFFICE_ASSISTANT => [self::CHAT, '/v1/models', '/v1/images/generations'],
    ];

    private function __construct()
    {
    }

    /** @return list<string> */
    public static function scopesThatReach(string $path): array
    {
        return array_keys(array_filter(self::PATHS, static fn (array $paths): bool => \in_array($path, $paths, true)));
    }

    /** Whether the request came with such a key. A signed-in browser session is no key. */
    public static function sent(Request $request): bool
    {
        $key = $request->attributes->get('api_key');

        return $key instanceof ApiKey && self::isOne($key->getScopes());
    }

    /** Whether it is the key of a coding client, whose models the administrator can restrict. */
    public static function sentByCodingClient(Request $request): bool
    {
        return self::sent($request) && self::names($request->attributes->get('api_key'), ApiKeyScope::MODELS);
    }

    /** Whether it is the key Synaplan made for the office editor. */
    public static function sentByEditor(Request $request): bool
    {
        return self::sent($request) && !self::names($request->attributes->get('api_key'), ApiKeyScope::MODELS);
    }

    private static function names(ApiKey $key, string $wanted): bool
    {
        return array_any($key->getScopes(), static fn (mixed $scope): bool => \is_string($scope) && $wanted === trim($scope));
    }

    /**
     * Another scope that opens chat completions by itself lifts the limit.
     *
     * @param array<int|string, mixed> $scopes
     */
    public static function isOne(array $scopes): bool
    {
        $others = array_filter($scopes, static fn (mixed $scope): bool => !\is_string($scope) || !isset(self::PATHS[trim($scope)]));

        return \count($others) < \count($scopes) && !self::opensChat($others);
    }

    /** @param array<int|string, mixed> $scopes */
    private static function opensChat(array $scopes): bool
    {
        return !ApiKeyScope::isRestricted($scopes) || ApiKeyScope::allows($scopes, self::CHAT, 'POST');
    }
}
