<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiKey;
use Symfony\Component\HttpFoundation\Request;

/**
 * A key with {@see ApiKeyScope::MODELS}: it runs the chat models of the
 * account and reaches nothing else through them. A coding client gets one
 * when it signs in ({@see \App\Service\CodingClient\CodingLoginKeys}).
 *
 * The path alone does not hold that line. A chat completion may also name an
 * assistant, which carries a person's instructions, or ask for Synaplan's own
 * tools, which reach their connected services. So the gateway asks here
 * before it takes either.
 */
final class ModelsOnlyKey
{
    /** @var list<string> */
    public const PATHS = [
        '/v1/chat/completions',
        '/v1/models',
        '/v1/coding/config',
    ];

    private function __construct()
    {
    }

    /** Whether the request came with such a key. A signed-in browser session is no key. */
    public static function sent(Request $request): bool
    {
        $key = $request->attributes->get('api_key');

        return $key instanceof ApiKey && self::isOne($key->getScopes());
    }

    /**
     * Another scope that opens chat completions by itself lifts the limit.
     *
     * @param array<int|string, mixed> $scopes
     */
    public static function isOne(array $scopes): bool
    {
        $others = array_filter($scopes, static fn (mixed $scope): bool => !\is_string($scope) || ApiKeyScope::MODELS !== trim($scope));

        return \count($others) < \count($scopes) && !self::opensChat($others);
    }

    /** @param array<int|string, mixed> $scopes */
    private static function opensChat(array $scopes): bool
    {
        return !ApiKeyScope::isRestricted($scopes) || ApiKeyScope::allows($scopes, self::PATHS[0], 'POST');
    }
}
