<?php

declare(strict_types=1);

namespace App\Service\CodingClient;

use App\Service\Security\PurposeKey;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The two halves of a `kilo auth login`: the code, which is part of the
 * address the person opens, and the secret, which only the login command
 * holds.
 *
 * An address ends up in the browser history and in access logs. So the code
 * alone collects no key. The secret names the moment the login lapses and is
 * signed together with the code, so nothing has to be stored to check either,
 * and no pause of the terminal makes a login last longer.
 */
final readonly class CodingLoginTickets
{
    private const SIGNATURE_LENGTH = 32;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private string $appSecret,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{code: string, secret: string} */
    public function issue(): array
    {
        $code = CodingLogin::newCode();
        $expiresAt = $this->clock->now()->getTimestamp() + CodingLogin::MAX_WAIT_SECONDS;

        return ['code' => $code, 'secret' => $expiresAt.'.'.$this->signatureOf($code, $expiresAt)];
    }

    /**
     * When the login with this code lapses, or lapsed, as a Unix time. Null
     * when the secret does not belong to the code.
     */
    public function expiryOf(string $code, #[\SensitiveParameter] string $secret): ?int
    {
        if (1 !== preg_match('/^([1-9]\d{9,10})\.([0-9a-f]+)$/D', $secret, $parts)) {
            return null;
        }
        $expiresAt = (int) $parts[1];

        return hash_equals($this->signatureOf($code, $expiresAt), $parts[2]) ? $expiresAt : null;
    }

    private function signatureOf(string $code, int $expiresAt): string
    {
        return substr(hash_hmac('sha256', $code.'.'.$expiresAt, PurposeKey::derive($this->appSecret, PurposeKey::CODING_LOGIN)), 0, self::SIGNATURE_LENGTH);
    }
}
