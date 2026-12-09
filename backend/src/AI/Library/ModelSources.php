<?php

declare(strict_types=1);

namespace App\AI\Library;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Every registered {@see ModelSource}, by id.
 */
final readonly class ModelSources
{
    /** @var array<string, ModelSource> */
    private array $byId;

    /**
     * @param iterable<ModelSource> $sources
     */
    public function __construct(
        #[AutowireIterator(ModelSource::TAG)]
        iterable $sources,
    ) {
        $byId = [];
        foreach ($sources as $source) {
            $byId[$source->id()] = $source;
        }
        ksort($byId);
        $this->byId = $byId;
    }

    public function find(string $id): ?ModelSource
    {
        return $this->byId[strtolower(trim($id))] ?? null;
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_keys($this->byId);
    }

    /**
     * @return list<ModelSource>
     */
    public function all(): array
    {
        return array_values($this->byId);
    }
}
