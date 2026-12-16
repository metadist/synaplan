<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use PHPUnit\Framework\MockObject\Stub;

/**
 * Lets a stubbed ModelRepository answer catalog keys the way a freshly
 * seeded install does: every catalog model sits at the id the catalog names.
 */
final class CatalogKeyModels
{
    /**
     * @template T of ModelRepository&Stub
     *
     * @param T $models
     *
     * @return T
     */
    public static function seeded(ModelRepository&Stub $models): ModelRepository&Stub
    {
        $models->method('findIdByCatalogKey')->willReturnCallback(
            static fn (string $key): ?int => ModelCatalog::findBidByKey($key),
        );
        $models->method('findIdsByCatalogKeys')->willReturnCallback(
            static fn (array $keys): array => array_map(static fn (string $key): int => (int) ModelCatalog::findBidByKey($key), $keys),
        );

        return self::storedReferences($models);
    }

    /**
     * Lets a stubbed ModelRepository read a stored model setting the way the
     * real one does: an id as it is, a catalog key through the stub's own
     * findIdByCatalogKey().
     *
     * @template T of ModelRepository&Stub
     *
     * @param T $models
     *
     * @return T
     */
    public static function storedReferences(ModelRepository&Stub $models): ModelRepository&Stub
    {
        $models->method('findIdByStoredReference')->willReturnCallback(static function (?string $stored) use ($models): ?int {
            $reference = ModelRepository::storedReference($stored);

            return is_string($reference) ? $models->findIdByCatalogKey($reference) : $reference;
        });

        return $models;
    }
}
