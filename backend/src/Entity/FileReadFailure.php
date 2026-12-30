<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Why a file could not be read (`BFAILURE`): a short code the Files page says
 * in the user's language. Set with the failed vector state, dropped with any
 * other ({@see File::setVectorState()}, {@see File::markVectorized()}).
 */
trait FileReadFailure
{
    #[ORM\Column(name: 'BFAILURE', length: 32, nullable: true)]
    private ?string $failure = null;

    public function getFailure(): ?string
    {
        return $this->failure;
    }

    public function markReadFailed(string $failure): self
    {
        $this->status = 'error';

        return $this->setVectorState(self::VECTOR_STATE_FAILED, $failure);
    }

    /** Whether a file in this state is one that could not be read. */
    public static function couldNotBeRead(string $status, string $vectorState): bool
    {
        return self::VECTOR_STATE_FAILED === $vectorState || \in_array($status, ['failed', 'error'], true);
    }
}
