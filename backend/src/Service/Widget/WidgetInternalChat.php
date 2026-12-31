<?php

declare(strict_types=1);

namespace App\Service\Widget;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard's internal chat: the owner talks to their own widget without
 * the visitor limits. Only the dashboard sends the header, always for a
 * signed-in person. A request without a sign-in is one whose sign-in ran out,
 * so it is asked to renew it instead of going on as a visitor's.
 */
final class WidgetInternalChat
{
    private const HEADER = 'X-Widget-Internal-Mode';

    public static function isRequested(Request $request): bool
    {
        return 'true' === $request->headers->get(self::HEADER);
    }

    public static function signInRequired(): WidgetRequestRefused
    {
        return WidgetRequestRefused::json(['error' => 'Not authenticated', 'reason' => 'internal_mode_sign_in'], Response::HTTP_UNAUTHORIZED);
    }
}
