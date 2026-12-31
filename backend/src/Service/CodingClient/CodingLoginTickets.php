<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Service\Security\PurposeKey;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The two halves of a `kilo auth login`: the code, which is part of the
 * address the person opens, and the secret, which only the login command
 * holds.
 *
 * An address ends up in the browser history and in access logs. So the code
 * alone collects no key. The secret is computed from the code, and nothing
 * has to be stored to check it.
 */
final readonly class CodingLoginTickets
{
    private const SECRET_LENGTH = 32;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private string $appSecret,
    ) {
    }

    /** @return array{code: string, secret: string} */
    public function issue(): array
    {
        $code = CodingLogin::newCode();

        return ['code' => $code, 'secret' => $this->secretOf($code)];
    }

    public function matches(string $code, #[\SensitiveParameter] string $secret): bool
    {
        return hash_equals($this->secretOf($code), $secret);
    }

    private function secretOf(string $code): string
    {
        return substr(hash_hmac('sha256', $code, PurposeKey::derive($this->appSecret, PurposeKey::CODING_LOGIN)), 0, self::SECRET_LENGTH);
    }
}
