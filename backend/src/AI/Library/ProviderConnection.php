<?php

declare(strict_types=1);

namespace App\AI\Library;

use App\AI\Catalog\ProviderCatalog;
use App\AI\Credential\ProviderKeyStore;

/**
 * Whether a source's provider can serve a model it lists: the provider is
 * registered and a platform key is stored or set in the environment.
 */
final readonly class ProviderConnection
{
    public function __construct(
        private ProviderCatalog $providers,
        private ProviderKeyStore $keys,
    ) {
    }

    public function isConnected(string $provider): bool
    {
        if (!$this->providers->has($provider) || !$this->keys->supports($provider)) {
            return false;
        }

        return $this->keys->getStatus($provider)['configured'];
    }
}
