<?php

declare(strict_types=1);

namespace App\Service\VectorSearch;

use Psr\Log\LoggerInterface;

/**
 * Creates a Qdrant collection and its payload indexes on first use, once per
 * process.
 *
 * Two requests can both find the collection missing and both try to create
 * it. Qdrant answers the second one with "already exists". That request must
 * go on and write its point: the collection it asked for is there.
 */
final class QdrantCollectionSetup
{
    /** @var array<string, true> */
    private array $ensured = [];

    public function __construct(
        private readonly QdrantRest $rest,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed>                       $vectors `vectors` block of the create request
     * @param array<string, string|array<string, mixed>> $indexes payload field => schema
     * @param string                                     $label   name for the log lines, e.g. `digests`
     */
    public function ensure(string $collection, array $vectors, array $indexes, string $label): void
    {
        if (isset($this->ensured[$collection])) {
            return;
        }

        if (!$this->exists($collection) && $this->create($collection, $vectors, $label)) {
            try {
                foreach ($indexes as $field => $schema) {
                    $this->createIndex($collection, $field, $schema);
                }
            } catch (\Throwable $e) {
                $this->logFailure($collection, $label, $e);

                throw $e;
            }
            $this->ensured[$collection] = true;
            $this->logger->info("Created Qdrant {$label} collection with indices", ['collection' => $collection]);

            return;
        }

        // The collection was there, or another request created it a moment
        // ago. Creating an index that exists is a no-op in Qdrant, so this
        // also adds indexes a long-lived collection does not have yet.
        $this->ensureIndexes($collection, $indexes);
        $this->ensured[$collection] = true;
    }

    /**
     * Drop and create the collection again with a new vector block.
     *
     * @param array<string, mixed>                       $vectors
     * @param array<string, string|array<string, mixed>> $indexes
     */
    public function recreate(string $collection, array $vectors, array $indexes): void
    {
        try {
            $this->rest->request('DELETE', "/collections/{$collection}");
            unset($this->ensured[$collection]);
            $this->logger->info('Dropped existing collection', ['collection' => $collection]);
        } catch (\Throwable $e) {
            $this->logger->debug('Collection drop skipped', ['collection' => $collection, 'error' => $e->getMessage()]);
        }

        $this->rest->request('PUT', "/collections/{$collection}", ['vectors' => $vectors]);
        foreach ($indexes as $field => $schema) {
            $this->createIndex($collection, $field, $schema);
        }
        $this->ensured[$collection] = true;
    }

    private function exists(string $collection): bool
    {
        try {
            $this->rest->request('GET', "/collections/{$collection}");

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $vectors
     *
     * @return bool false when another request created the collection first
     */
    private function create(string $collection, array $vectors, string $label): bool
    {
        try {
            $this->rest->request('PUT', "/collections/{$collection}", ['vectors' => $vectors]);

            return true;
        } catch (\Throwable $e) {
            if (self::isAlreadyExists($e)) {
                $this->logger->info("Qdrant {$label} collection was created by another request", ['collection' => $collection]);

                return false;
            }
            $this->logFailure($collection, $label, $e);

            throw $e;
        }
    }

    private static function isAlreadyExists(\Throwable $e): bool
    {
        return str_contains($e->getMessage(), 'HTTP 409') || str_contains($e->getMessage(), 'already exists');
    }

    private function logFailure(string $collection, string $label, \Throwable $e): void
    {
        $this->logger->error("Failed to create {$label} collection", [
            'collection' => $collection,
            'error' => $e->getMessage(),
        ]);
    }

    /** @param string|array<string, mixed> $schema */
    private function createIndex(string $collection, string $field, string|array $schema): void
    {
        $this->rest->request('PUT', "/collections/{$collection}/index", [
            'field_name' => $field,
            'field_schema' => $schema,
        ]);
    }

    /** @param array<string, string|array<string, mixed>> $indexes */
    private function ensureIndexes(string $collection, array $indexes): void
    {
        foreach ($indexes as $field => $schema) {
            try {
                $this->createIndex($collection, $field, $schema);
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to ensure payload index', [
                    'collection' => $collection,
                    'field' => $field,
                    'type' => $schema,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
