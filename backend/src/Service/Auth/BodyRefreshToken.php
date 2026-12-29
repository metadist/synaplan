<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Symfony\Component\HttpFoundation\Request;

/**
 * The refresh token the native app sends in a JSON body.
 *
 * The app keeps no cookies, so it presents its refresh token as
 * `{"refreshToken": "..."}` when it renews its session and when it signs
 * out. Only a JSON body is read: a cross-site form cannot send one, so it
 * cannot plant a session of its own in someone's browser.
 */
final class BodyRefreshToken
{
    public const FIELD = 'refreshToken';

    public static function of(Request $request): ?string
    {
        if ('json' !== $request->getContentTypeFormat()) {
            return null;
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return null;
        }

        $token = $body[self::FIELD] ?? null;

        return is_string($token) && '' !== $token ? $token : null;
    }
}
