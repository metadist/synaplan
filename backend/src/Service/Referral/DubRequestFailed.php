<?php

declare(strict_types=1);

namespace App\Service\Referral;

/**
 * Dub did not record an event. Retryable when another try can succeed: Dub
 * or the network was down, the rate limit was hit, or the lead of a sale is
 * not recorded yet.
 */
final class DubRequestFailed extends \RuntimeException
{
    private function __construct(string $message, private readonly bool $retryable)
    {
        parent::__construct($message);
    }

    public static function retryable(string $message): self
    {
        return new self($message, true);
    }

    public static function final(string $message): self
    {
        return new self($message, false);
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
