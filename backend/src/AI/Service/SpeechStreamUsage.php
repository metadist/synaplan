<?php

declare(strict_types=1);

namespace App\AI\Service;

use App\AI\Pipeline\AiUsage;

/**
 * What a streamed synthesis is billed for, for the caller that writes its
 * usage row.
 *
 * A stored synthesis returns after the provider answered, so its result
 * carries the usage. A stream returns before the first chunk: the provider
 * hands its usage out once, when the stream has ended, and the pipeline takes
 * it then. It is kept here so the caller can read it after the last chunk.
 */
final class SpeechStreamUsage
{
    private ?AiUsage $reported = null;

    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly ?int $modelId,
        public readonly int $characters,
    ) {
    }

    public function keep(AiUsage $usage): AiUsage
    {
        $this->reported = $usage;

        return $usage;
    }

    /**
     * The metadata of the usage row, as the usage hook builds it for the
     * same call: the characters of the text, and the speech tokens and the
     * length of the audio where the provider reported them.
     *
     * @return array{provider: string, model: string, model_id: int|null, media_usage: array<string, mixed>}
     */
    public function rowMetadata(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'model_id' => $this->modelId,
            'media_usage' => ['characters' => $this->characters] + SpeechCallUsage::mediaUsage($this->reported),
        ];
    }
}
