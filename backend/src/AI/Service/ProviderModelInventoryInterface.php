<?php

declare(strict_types=1);

namespace App\AI\Service;

/**
 * Reads which models a provider currently serves.
 *
 * Exists so availability logic can be exercised without provider credentials or
 * network access — see `ModelAvailabilityCheckerTest`.
 */
interface ProviderModelInventoryInterface
{
    /**
     * The provider's full model list, or why it could not be obtained. For
     * HuggingFace it is the router's list: one id per model and live partner.
     *
     * @param bool $keyAccepted the caller has just asked the provider's key
     *                          endpoint and got a yes. A provider whose list
     *                          is public is then not asked about the key a
     *                          second time; for every other provider the list
     *                          itself is the key check and nothing changes.
     */
    public function fetch(string $provider, bool $keyAccepted = false): ProviderModelListing;

    /**
     * Whether the provider still knows one specific model id.
     */
    public function probe(string $provider, string $providerModelId): ModelProbeResult;
}
