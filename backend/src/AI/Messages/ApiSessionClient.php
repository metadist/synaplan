<?php

declare(strict_types=1);

namespace App\AI\Messages;

use App\Entity\ApiKey;
use App\Entity\User;
use App\Security\ApiKeyScope;
use App\Security\ModelsOnlyKey;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who an API-session chat belongs to, and the title stamp shown in history.
 *
 * POST /v1/messages used to label every caller "Claude Code". A paired
 * Synaplan Desktop key (or a client that names itself in the User-Agent)
 * is a different product and must not share that title.
 */
final class ApiSessionClient
{
    public const CLAUDE_CODE = 'claude-code';
    public const DESKTOP = 'synaplan-desktop';
    public const KILO_CODE = 'kilo-code';
    public const OPENCODE = 'opencode';
    public const COLLABORA = 'collabora';
    public const OPENAI_API = 'openai-api';

    private const USAGE_OPENAI_API = 'OPENAI_API';
    private const USAGE_OFFICE_EDITOR = 'COLLABORA';

    /** The client of a `/v1/messages` request. */
    public static function fromRequest(Request $request): string
    {
        $key = $request->attributes->get('api_key');
        if ($key instanceof ApiKey && ApiKeyScope::isPairedDesktop($key->getScopes())) {
            return self::DESKTOP;
        }
        $named = self::namedInHeaders($request);
        if (null !== $named) {
            return $named;
        }
        // A full key is Claude Code (or another general client) even when
        // the process names itself synaplan-desktop. Only a paired desktop
        // key, or a request with no key, may use that user agent.
        if ($key instanceof ApiKey && self::includesWildcard($key->getScopes())) {
            return self::CLAUDE_CODE;
        }

        $agent = strtolower((string) $request->headers->get('User-Agent', ''));
        if (str_contains($agent, 'synaplan-desktop')) {
            return self::DESKTOP;
        }

        return self::CLAUDE_CODE;
    }

    /** The client of a request to an OpenAI compatible route. */
    public static function ofOpenAiRequest(Request $request): string
    {
        if (ModelsOnlyKey::sentByEditor($request)) {
            return self::COLLABORA;
        }

        return self::namedInHeaders($request) ?? self::OPENAI_API;
    }

    /** What the usage statistics call the channel of a request to an OpenAI compatible route. */
    public static function usageSource(string $client): string
    {
        return self::COLLABORA === $client ? self::USAGE_OFFICE_EDITOR : self::USAGE_OPENAI_API;
    }

    public static function isCodingClient(string $client): bool
    {
        return \in_array($client, [self::KILO_CODE, self::OPENCODE], true);
    }

    /**
     * Kilo Code is built on OpenCode and names itself in the title header
     * too, so it is looked for first.
     */
    private static function namedInHeaders(Request $request): ?string
    {
        $agent = strtolower((string) $request->headers->get('User-Agent', ''));
        if (str_starts_with($agent, 'kilo-code/') || 'kilo code' === strtolower(trim((string) $request->headers->get('X-Title', '')))) {
            return self::KILO_CODE;
        }

        // The editor's server sends the requests, not the browser: "COOLWSD HTTP Agent 26.04.7.1".
        if (str_starts_with($agent, 'coolwsd ')) {
            return self::COLLABORA;
        }

        return str_starts_with($agent, 'opencode/') ? self::OPENCODE : null;
    }

    /**
     * @param array<int|string, mixed> $scopes
     */
    private static function includesWildcard(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if (\is_string($scope) && ApiKeyScope::WILDCARD === trim($scope)) {
                return true;
            }
        }

        return false;
    }

    public static function label(string $client): string
    {
        return match ($client) {
            self::CLAUDE_CODE => 'Claude Code',
            self::DESKTOP => 'Synaplan Desktop',
            self::KILO_CODE => 'Kilo Code',
            self::OPENCODE => 'OpenCode',
            self::COLLABORA => 'Collabora',
            self::OPENAI_API => 'API client (OpenAI-compatible)',
            default => 'API client',
        };
    }

    /**
     * Account timezone when it is a real IANA name, otherwise UTC.
     * The server clock is not the person's local time.
     */
    public static function localStamp(User $user, ?\DateTimeImmutable $now = null): string
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $name = $user->getUserDetails()['timezone'] ?? '';
        $explicit = false;
        $tz = new \DateTimeZone('UTC');
        if (\is_string($name) && '' !== trim($name)) {
            try {
                $tz = new \DateTimeZone(trim($name));
                $explicit = true;
            } catch (\Throwable) {
                $tz = new \DateTimeZone('UTC');
            }
        }

        $stamp = $now->setTimezone($tz)->format('Y-m-d H:i');
        // No account timezone: mark UTC so the chat list can show the viewer's clock.
        if (!$explicit) {
            return $stamp.'Z';
        }

        return $stamp;
    }

    /**
     * Keep the original stamp when an in-progress desktop session was titled
     * as Claude Code before the client id was distinguished.
     */
    public static function retitleDesktop(string $title): ?string
    {
        if (1 !== preg_match('/^Claude Code · (\d{4}-\d{2}-\d{2} \d{2}:\d{2}Z?)$/', trim($title), $match)) {
            return null;
        }

        return self::label(self::DESKTOP).' · '.$match[1];
    }
}
