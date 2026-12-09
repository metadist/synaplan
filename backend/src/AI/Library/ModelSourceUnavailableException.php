<?php

declare(strict_types=1);

namespace App\AI\Library;

/**
 * A source's list could not be read: no key, a transport error, an HTTP
 * error or a body that is not a model list. The message names the source
 * and the reason, never a key.
 */
final class ModelSourceUnavailableException extends \RuntimeException
{
}
