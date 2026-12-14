<?php

declare(strict_types=1);

namespace App\Service\Run;

/**
 * A run whose keys live only as long as someone keeps them alive. Every
 * write gives the state, its events and its marks this lifetime again,
 * running or finished; nothing outlives it (no retention window).
 */
interface ShortLivedRunState extends RunState
{
    /** Seconds the run is kept after its last write, or null for the kind's own expiry. */
    public function lifetimeSeconds(): ?int;
}
