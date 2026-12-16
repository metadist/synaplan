<?php

declare(strict_types=1);

namespace App\Service\Referral;

use Symfony\Component\HttpFoundation\Request;

/**
 * The click id of a partner referral link (Dub's `dub_id`).
 *
 * A partner link redirects to the website with `?dub_id=…`. The id reaches
 * this backend in one of two ways: the frontend sends it in the request
 * (body or query field {@see FIELD}) when it came in the address of this
 * visit, or the browser sends the first-party cookie {@see COOKIE} that the
 * website writes after the visitor opted in. The field wins: it is the click
 * of this visit.
 */
final class ReferralClickId
{
    /** The cookie name Dub's own script uses; the website writes the same name. */
    public const COOKIE = 'dub_id';

    /** The request field the frontend fills when the id came in the URL. */
    public const FIELD = 'referralClickId';

    /** Dub click ids are short URL-safe ids. Anything else is not stored or sent. */
    private const PATTERN = '/^[A-Za-z0-9_-]{6,64}$/';

    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return 1 === preg_match(self::PATTERN, $value) ? $value : null;
    }

    /**
     * Reads the raw values, so a field sent as a list is ignored instead of
     * failing the request.
     */
    public static function fromRequest(Request $request): ?string
    {
        return self::normalize(self::bodyField($request))
            ?? self::normalize($request->query->all()[self::FIELD] ?? null)
            ?? self::normalize($request->cookies->all()[self::COOKIE] ?? null);
    }

    private static function bodyField(Request $request): mixed
    {
        if ('json' !== $request->getContentTypeFormat()) {
            return $request->request->all()[self::FIELD] ?? null;
        }
        $body = json_decode($request->getContent(), true);

        return is_array($body) ? ($body[self::FIELD] ?? null) : null;
    }
}
