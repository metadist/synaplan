<?php

declare(strict_types=1);

namespace App\Service\Auth;

/**
 * An identity provider that gave no answer: its discovery document could not
 * be read, the request did not get through, or it answered with a server
 * error or a "try again" status.
 *
 * This is not a refusal. A session that could not be refreshed for this
 * reason is still open, and the next try may succeed. The message is safe to
 * log; it never carries token contents.
 */
final class OidcProviderUnavailableException extends \RuntimeException
{
    public const ERROR_CODE = 'OIDC_PROVIDER_UNAVAILABLE';
}
