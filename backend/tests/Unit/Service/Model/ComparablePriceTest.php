<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Model;

use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Service\Model\ComparablePrice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparablePriceTest extends TestCase
{
    /**
     * @param array{amount: float, unit: string}|null $expected
     */
    #[DataProvider('prices')]
    public function testAPriceIsNamedInAUnitOtherModelsShare(float $in, string $inUnit, float $out, string $outUnit, ?array $expected): void
    {
        $model = (new Model())->setPriceIn($in)->setInUnit($inUnit)->setPriceOut($out)->setOutUnit($outUnit);

        self::assertSame($expected, ComparablePrice::of($model));
    }

    /**
     * @return iterable<string, array{float, string, float, string, array{amount: float, unit: string}|null}>
     */
    public static function prices(): iterable
    {
        yield 'per hour' => [0.111, 'perhour', 0.0, '-', ['amount' => 0.111, 'unit' => 'hour']];
        yield 'per minute' => [0.0045, 'permin', 0.0, '-', ['amount' => 0.27, 'unit' => 'hour']];
        yield 'per minute, both sides' => [0.003, 'permin', 0.002, 'permin', ['amount' => 0.3, 'unit' => 'hour']];
        yield 'per second' => [0.0, '-', 0.05, 'persec', ['amount' => 180.0, 'unit' => 'hour']];
        yield 'per clip' => [0.0, '-', 0.35, 'per_generation', ['amount' => 0.35, 'unit' => 'generation']];
        yield 'per token' => [0.15, 'per1M', 0.6, 'per1M', ['amount' => 0.75, 'unit' => '1M tokens']];
        yield 'per thousand tokens' => [0.002, 'per1K', 0.0, '-', ['amount' => 2.0, 'unit' => '1M tokens']];
        yield 'per character' => [0.000015, 'perChar', 0.0, 'perChar', ['amount' => 15.0, 'unit' => '1M characters']];
        yield 'per image' => [0.0, 'perImage', 0.04, 'perImage', ['amount' => 0.04, 'unit' => 'image']];
        yield 'tokens in, images out' => [5.0, 'per1M', 0.04, 'perpic', ['amount' => 0.04, 'unit' => 'image']];
        yield 'unit billing does not know' => [2.0, 'perPage', 0.0, '-', ['amount' => 2.0, 'unit' => 'perpage']];
        yield 'free' => [0.0, 'free', 0.0, '-', null];
        yield 'zero' => [0.0, 'per1M', 0.0, 'per1M', null];
    }

    /**
     * A unit new to the catalog needs a line in ComparablePrice. Without one its
     * models are compared only with each other.
     */
    public function testEveryUnitOfTheCatalogIsKnown(): void
    {
        $known = ['1M tokens', '1M characters', 'hour', 'image', 'generation'];
        foreach (ModelCatalog::all() as $entry) {
            foreach ([$entry['inUnit'], $entry['outUnit']] as $unit) {
                $price = ComparablePrice::of((new Model())->setPriceIn(1.0)->setInUnit($unit)->setPriceOut(0.0));
                if (null !== $price) {
                    self::assertContains($price['unit'], $known, $unit);
                }
            }
        }
    }
}
