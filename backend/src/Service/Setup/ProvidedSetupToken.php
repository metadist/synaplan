<?php

declare(strict_types=1);

namespace App\Service\Setup;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A setup token the deployment supplies in SETUP_TOKEN instead of the one the
 * backend prints to its log.
 *
 * A hosting panel that generates secrets (Coolify, a Helm chart) can create
 * the value and show it next to the service, so the operator copies it from
 * there and never has to open a container log. The proof stays the same: only
 * someone who can read this deployment's configuration knows the token.
 *
 * A value that is too short to resist guessing is ignored, and the backend
 * falls back to its own random token.
 */
final readonly class ProvidedSetupToken
{
    /**
     * Letters and digits that must remain after normalizing. Twenty of them
     * carry about as much entropy as a token the backend makes itself.
     */
    public const MIN_LENGTH = 20;

    private string $normalized;

    public function __construct(
        #[\SensitiveParameter]
        #[Autowire('%env(string:SETUP_TOKEN)%')]
        string $value,
    ) {
        $this->normalized = self::normalize($value);
    }

    /**
     * Case, spaces, dashes and every other separator do not matter, so a
     * hand-typed token works.
     */
    public static function normalize(#[\SensitiveParameter] string $token): string
    {
        $normalized = preg_replace('/[^A-Z0-9]/', '', strtoupper($token));

        return is_string($normalized) ? $normalized : '';
    }

    public function isSet(): bool
    {
        return '' !== $this->normalized;
    }

    public function isUsable(): bool
    {
        return strlen($this->normalized) >= self::MIN_LENGTH;
    }

    /**
     * False whenever the supplied token is not usable.
     */
    public function matches(#[\SensitiveParameter] string $candidate): bool
    {
        return $this->isUsable() && hash_equals($this->normalized, self::normalize($candidate));
    }
}
