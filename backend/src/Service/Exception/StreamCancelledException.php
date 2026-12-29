<?php

declare(strict_types=1);

namespace App\Service\Exception;

use App\Service\Usage\RecordedUsage;

/**
 * Raised inside the SSE stream callback when the running turn was EXPLICITLY
 * cancelled by the user (Stop button → /stop-stream or the guest counterpart
 * → /api/v1/guest/stop-stream, both flagging the MediaCancellationStore), or
 * inside a model call of a chat run whose person stopped the run
 * ({@see \App\Service\Http\ConnectionHeartbeat::stoppable()}).
 *
 * Deliberately distinct from a bare client disconnect: since the
 * detach-on-navigation change (issues #1142/#1223/#1225) a disconnect never
 * aborts the turn, so "cancelled" and "disconnected" must not share an
 * exception or log message. Also distinct from
 * {@see \App\AI\Exception\ProviderCancelledException}, which is scoped to a
 * single media node and extends ProviderException (rendered as a provider
 * outcome), whereas this one ends the whole streamed turn silently.
 */
final class StreamCancelledException extends \RuntimeException
{
    /** @var array<string, int|float> */
    private array $usage = [];

    /** The usage row of the stopped call; null when none was written. */
    private ?RecordedUsage $billed = null;

    /**
     * Keeps what the provider had named of its usage when the stream was
     * stopped ({@see \App\AI\Stream\UsageAtStop}).
     *
     * @param array<string, int|float> $usage the charge a provider named itself is a float
     */
    public function carryUsage(array $usage): void
    {
        $this->usage = $usage;
    }

    /**
     * @return array<string, int|float> empty when the provider named nothing before the Stop
     */
    public function carriedUsage(): array
    {
        return $this->usage;
    }

    public function carryBill(RecordedUsage $billed): void
    {
        $this->billed = $billed;
    }

    public function carriedBill(): ?RecordedUsage
    {
        return $this->billed;
    }

    /**
     * The Stop inside an error. A provider's stream loop catches what the
     * chunk callback threw and wraps it into an error of its own, which
     * would count a person's Stop as a failure of the provider.
     */
    public static function within(\Throwable $error): ?self
    {
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            if ($e instanceof self) {
                return $e;
            }
        }

        return null;
    }
}
