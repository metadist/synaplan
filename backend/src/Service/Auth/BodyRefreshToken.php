<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Symfony\Component\HttpFoundation\Request;

/**
 * The session tokens the native app sends in a JSON body.
 *
 * The app keeps no cookies, so it presents its refresh token as
 * `{"refreshToken": "..."}` when it renews its session and when it signs
 * out. Only a JSON body is read: a cross-site form cannot send one, so it
 * cannot plant a session of its own in someone's browser.
 *
 * A refresh also names the access token it replaces, as `accessToken`. That is
 * how the server learns that an administrator is viewing the app as another
 * user ({@see ImpersonationService}). The token is expired by then and proves
 * nothing on its own.
 */
final class BodyRefreshToken
{
    public const FIELD = 'refreshToken';
    public const ACCESS_FIELD = 'accessToken';

    public static function of(Request $request): ?string
    {
        return self::field($request, self::FIELD);
    }

    public static function accessTokenOf(Request $request): ?string
    {
        return self::field($request, self::ACCESS_FIELD);
    }

    private static function field(Request $request, string $name): ?string
    {
        if ('json' !== $request->getContentTypeFormat()) {
            return null;
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return null;
        }

        $token = $body[$name] ?? null;

        return is_string($token) && '' !== $token ? $token : null;
    }
}
