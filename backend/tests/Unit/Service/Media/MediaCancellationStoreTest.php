<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Service\Media\MediaCancellationStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Unit tests for {@see MediaCancellationStore} — the cross-process Stop-button
 * flag store. Uses an in-memory PSR-6 adapter (the real one is the shared app
 * cache).
 */
class MediaCancellationStoreTest extends TestCase
{
    public function testNothingIsCancelledByDefault(): void
    {
        $store = new MediaCancellationStore(new ArrayAdapter());

        self::assertFalse($store->isCancelled(1, 't1'));
        self::assertFalse($store->isCancelled(1, 't1', 'n1'));
    }

    public function testTrackScopeCancelsEveryNode(): void
    {
        $store = new MediaCancellationStore(new ArrayAdapter());

        $store->requestCancel(1, 't1');

        self::assertTrue($store->isCancelled(1, 't1'));
        self::assertTrue($store->isCancelled(1, 't1', 'n1'));
        self::assertTrue($store->isCancelled(1, 't1', 'n2'));
    }

    public function testNodeScopeCancelsOnlyThatNode(): void
    {
        $store = new MediaCancellationStore(new ArrayAdapter());

        $store->requestCancel(1, 't1', 'n2');

        self::assertTrue($store->isCancelled(1, 't1', 'n2'));
        self::assertFalse($store->isCancelled(1, 't1', 'n3'));
        // The whole-track scope must stay clean — siblings keep running.
        self::assertFalse($store->isCancelled(1, 't1'));
    }

    public function testIsolatedAcrossTracks(): void
    {
        $store = new MediaCancellationStore(new ArrayAdapter());

        $store->requestCancel(1, 't1');

        self::assertFalse($store->isCancelled(1, 't2'));
        self::assertFalse($store->isCancelled(1, 't2', 'n1'));
    }

    /** The app numbers turns by the clock, so two people can have the same number. */
    public function testAFlagHoldsForTheTurnsOfOnePerson(): void
    {
        $store = new MediaCancellationStore(new ArrayAdapter());

        $store->requestCancel(1, 't1');
        $store->requestCancel(1, 't2', 'n1');

        self::assertFalse($store->isCancelled(2, 't1'));
        self::assertFalse($store->isCancelled(2, 't1', 'n1'));
        self::assertFalse($store->isCancelled(2, 't2', 'n1'));
        self::assertFalse($store->isCancelled(11, 't1'), 'a number that only looks the same when written behind each other');
    }

    public function testBlankIdentifiersAreNoOps(): void
    {
        $store = new MediaCancellationStore(new ArrayAdapter());

        $store->requestCancel(1, '');

        self::assertFalse($store->isCancelled(1, ''));
        self::assertFalse($store->isCancelled(1, 't1'));
    }
}
