<?php

declare(strict_types=1);

namespace App\Service\Chat\Stream;

use App\AI\Service\ProviderDisplayNames;
use App\Service\Media\MediaCancellationStore;
use App\Service\Realtime\SseWriter;

/**
 * Builds the per-turn relays between the message pipeline and the client.
 */
final readonly class StreamRelayFactory
{
    public function __construct(
        private MediaCancellationStore $cancellationStore,
        private ?ProviderDisplayNames $providerDisplayNames = null,
    ) {
    }

    /**
     * @param ContinuationSeam|null $seam set when the turn goes on with a cut-off answer
     */
    public function chunks(SseWriter $sse, StreamTurnRequest $turn, ?ContinuationSeam $seam = null): StreamChunkRelay
    {
        return new StreamChunkRelay($sse, $this->cancellationStore, (int) $turn->caller->user->getId(), (string) $turn->trackId, seam: $seam);
    }

    public function statuses(SseWriter $sse): StreamStatusRelay
    {
        return new StreamStatusRelay($sse, $this->providerDisplayNames);
    }
}
