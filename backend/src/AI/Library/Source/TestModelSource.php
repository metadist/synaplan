<?php

declare(strict_types=1);

namespace App\AI\Library\Source;

use App\AI\Library\ListedCapabilities;
use App\AI\Library\ListedFacts;
use App\AI\Library\ListedHost;
use App\AI\Library\ListedModel;
use App\AI\Library\ListedPrices;
use App\AI\Library\ModelSource;
use App\AI\Library\SourceListing;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * A fixed listing served by the `test` provider, for tests of the library
 * without a network: a chat model, a model that reads images, and one
 * priced above the default workspace limit of $5 / $15 per million.
 */
#[When(env: 'test')]
final readonly class TestModelSource implements ModelSource
{
    public const ID = 'test';

    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function service(): string
    {
        return self::ID;
    }

    public function isUsable(): bool
    {
        return true;
    }

    public function listing(): SourceListing
    {
        return SourceListing::read([
            self::model('test/library-chat', 'Library Chat', ['chat'], ['tool_use', 'structured_output'], new ListedPrices(0.5, 1.5, 0.05)),
            self::model('test/library-vision', 'Library Vision', ['chat', 'pic2text'], ['tool_use', 'vision'], new ListedPrices(1.0, 3.0)),
            self::model('test/library-pricey', 'Library Pricey', ['chat'], ['reasoning'], new ListedPrices(20.0, 60.0)),
        ], $this->clock->now());
    }

    public function hosts(string $providerId): ?array
    {
        $model = $this->listing()->find($providerId);

        return null === $model ? null : [new ListedHost('test', 'Test Provider', $model->prices, null, 131072, 8192, 100.0, true, true)];
    }

    /**
     * @param list<string> $tasks
     * @param list<string> $features
     */
    private static function model(string $id, string $name, array $tasks, array $features, ListedPrices $prices): ListedModel
    {
        return new ListedModel(
            source: self::ID,
            providerId: $id,
            name: $name,
            lab: 'test',
            groupKey: $id,
            capabilities: new ListedCapabilities($tasks, $features, 131072, 8192),
            prices: $prices,
            facts: new ListedFacts(openWeights: true, zeroRetention: true, jurisdiction: 'EU'),
            description: 'A fixed test model; the test provider answers it without a network.',
        );
    }
}
