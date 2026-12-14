<?php

declare(strict_types=1);

namespace App\AI\Library;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A consolidator whose model list Synaplan reads (02 §2.1): OpenRouter,
 * TensorX and the Hugging Face router; `test` in the test environment.
 */
#[AutoconfigureTag(self::TAG)]
interface ModelSource
{
    public const TAG = 'app.model_source';

    /** `openrouter`, `tensorx`, `huggingface`, `test`. */
    public function id(): string;

    /** The provider name the source's rows use as `BSERVICE`. */
    public function service(): string;

    /**
     * The source's provider is registered and has a key. Whether the
     * administrator ticked the source is the library's setting
     * (`MODELLIBRARY.SOURCES`), checked by its caller.
     */
    public function isUsable(): bool;

    /** The list, cached for an hour; see {@see SourceListing} for a failed read. */
    public function listing(): SourceListing;

    /**
     * Every host of one model with price, compression and uptime, or null
     * when the source has no hosts to choose from or cannot be read.
     *
     * @return list<ListedHost>|null
     */
    public function hosts(string $providerId): ?array;
}
