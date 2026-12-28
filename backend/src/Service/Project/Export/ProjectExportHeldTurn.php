<?php

declare(strict_types=1);

namespace App\Service\Project\Export;

use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockInterface;

/** The turn of one export, from the first byte collected to the last one sent. */
final readonly class ProjectExportHeldTurn
{
    /** @param ?LockInterface $place one of the places this server has for exports */
    public function __construct(
        private LockInterface $shared,
        private ?LockInterface $onThisServer,
        private ?LockInterface $place = null,
    ) {
    }

    public function with(?LockInterface $place): self
    {
        return new self($this->shared, $this->onThisServer, $place);
    }

    /** A download that takes longer than the shared lock lives keeps its turn; losing it is no reason to stop. */
    public function keep(): void
    {
        try {
            $this->shared->refresh();
        } catch (LockException) {
        }
    }

    public function release(): void
    {
        try {
            $this->shared->release();
        } catch (LockException) {
            // It ran out or its store is away; what this server holds is still given back.
        } finally {
            try {
                $this->onThisServer?->release();
            } finally {
                $this->place?->release();
            }
        }
    }
}
