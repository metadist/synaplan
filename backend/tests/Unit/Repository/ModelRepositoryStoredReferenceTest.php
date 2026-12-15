<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Repository\ModelRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A stored model setting holds a BID or a catalog key, and
 * ModelRepository::findIdByStoredReference() is the one place that reads it.
 */
final class ModelRepositoryStoredReferenceTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, int|string|null}>
     */
    public static function storedValues(): iterable
    {
        yield 'a BID' => ['42', 42];
        yield 'a BID with spaces' => [' 42 ', 42];
        yield 'a mock model of the test stack' => ['-1', -1];
        yield 'a mock model with spaces' => [' -2 ', -2];
        yield 'zero' => ['0', null];
        yield 'empty' => ['', null];
        yield 'blank' => ['   ', null];
        yield 'nothing stored' => [null, null];
        yield 'a catalog key' => [' anthropic:claude-sonnet-5:chat ', 'anthropic:claude-sonnet-5:chat'];
    }

    #[DataProvider('storedValues')]
    public function testAStoredValueIsAnIdOrAKey(?string $stored, int|string|null $reference): void
    {
        self::assertSame($reference, ModelRepository::storedReference($stored));
    }

    public function testAKeyIsResolvedOnThisInstallAndAnIdIsNot(): void
    {
        $models = $this->getMockBuilder(ModelRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findIdByCatalogKey'])
            ->getMock();
        $models->expects(self::once())->method('findIdByCatalogKey')
            ->with('anthropic:claude-sonnet-5:chat')
            ->willReturn(471);

        self::assertSame(471, $models->findIdByStoredReference('anthropic:claude-sonnet-5:chat'));
        self::assertSame(42, $models->findIdByStoredReference('42'));
        self::assertNull($models->findIdByStoredReference(''));
    }
}
