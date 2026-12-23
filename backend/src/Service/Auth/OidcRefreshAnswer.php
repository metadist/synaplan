<?php

declare(strict_types=1);

namespace App\Service\Auth;

/**
 * The tokens of a provider's answer to the refresh_token grant (HTTP 200).
 *
 * An answer without an access token as a non-empty string carries no
 * session. Another field of the wrong type counts as left out, so the
 * cookies are written from strings and a whole-second lifetime.
 */
final class OidcRefreshAnswer
{
    private const DEFAULT_LIFETIME = 3600;

    /**
     * Keycloak returns a fresh id_token on the refresh_token grant. Surfacing
     * it lets callers re-store the id_token cookie so the RP-Initiated Logout
     * id_token_hint stays current (#472). It is null when the provider omits
     * it: callers must not clobber the existing cookie in that case.
     *
     * @param array<mixed> $data         the decoded answer
     * @param string       $refreshToken the refresh token sent, kept when the provider does not rotate it
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, token_type: string, id_token: string|null}|null
     */
    public static function tokens(array $data, string $refreshToken): ?array
    {
        $accessToken = self::text($data, 'access_token');
        if (null === $accessToken) {
            return null;
        }
        $expiresIn = $data['expires_in'] ?? null;

        return [
            'access_token' => $accessToken,
            'refresh_token' => self::text($data, 'refresh_token') ?? $refreshToken,
            'expires_in' => is_numeric($expiresIn) ? (int) $expiresIn : self::DEFAULT_LIFETIME,
            'token_type' => self::text($data, 'token_type') ?? 'Bearer',
            'id_token' => self::text($data, 'id_token'),
        ];
    }

    /**
     * @param array<mixed> $data
     */
    private static function text(array $data, string $field): ?string
    {
        $value = $data[$field] ?? null;

        return is_string($value) && '' !== $value ? $value : null;
    }
}
