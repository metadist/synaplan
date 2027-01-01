<?php

declare(strict_types=1);

namespace App\Service\Usage;

use App\Entity\Model;
use App\Entity\ModelPriceHistory;
use App\Model\ScheduledPriceSteps;
use App\Repository\ModelPriceHistoryRepository;

/**
 * The prices a call is billed at: the one an administrator or a price sync
 * entered for that time, else the one on the row of the model, moved on by a
 * price change the provider announced for a date.
 *
 * Everything that has to know what a model costs asks here, so that a bill,
 * the prices a coding client shows and the question whether a model is free
 * never disagree. The long-context rates and the fee are added afterwards.
 *
 * @phpstan-type PriceSnapshot array{price_in: string, price_out: string, in_unit: string, out_unit: string, cache_price_in: string|null, source: string, scheduled_step?: string}
 */
final readonly class PriceSnapshots
{
    public function __construct(
        private ModelPriceHistoryRepository $history,
    ) {
    }

    /**
     * @param int|null $timestamp the time of the call; null for now
     *
     * @return PriceSnapshot
     */
    public function of(Model $model, ?int $timestamp): array
    {
        $at = self::at($timestamp);

        return self::snapshot($model, $this->history->findPriceAtTimestamp($model, $at), $at);
    }

    /**
     * The same for a whole list, with one query.
     *
     * @param list<Model> $models
     *
     * @return array<int, PriceSnapshot> by the id of the model
     */
    public function ofAll(array $models, int $timestamp): array
    {
        $at = self::at($timestamp);
        $entries = $this->history->findPricesAtTimestamp($models, $at);

        $snapshots = [];
        foreach ($models as $model) {
            $id = (int) $model->getId();
            $snapshots[$id] = self::snapshot($model, $entries[$id] ?? null, $at);
        }

        return $snapshots;
    }

    /**
     * Whether tokens of this model cost anything right now. Where they cost
     * nothing, no budget ever runs out.
     */
    public function isCharged(Model $model): bool
    {
        $price = $this->of($model, null);

        return (TokenRates::perToken((float) $price['price_in'], $price['in_unit']) ?? 0.0) > 0.0
            || (TokenRates::perToken((float) $price['price_out'], $price['out_unit']) ?? 0.0) > 0.0;
    }

    private static function at(?int $timestamp): \DateTime
    {
        return null === $timestamp || 0 === $timestamp ? new \DateTime() : (new \DateTime())->setTimestamp($timestamp);
    }

    /** @return PriceSnapshot */
    private static function snapshot(Model $model, ?ModelPriceHistory $entry, \DateTimeInterface $at): array
    {
        if (null !== $entry) {
            return self::withScheduledStep($model, [
                'price_in' => $entry->getPriceIn(),
                'price_out' => $entry->getPriceOut(),
                'in_unit' => $entry->getInUnit(),
                'out_unit' => $entry->getOutUnit(),
                'cache_price_in' => $entry->getCachePriceIn(),
                'source' => 'history',
            ], $at);
        }

        $cachePrice = $model->getJson()['cache_read_price_per_1M'] ?? null;

        return self::withScheduledStep($model, [
            'price_in' => number_format($model->getPriceIn(), 8, '.', ''),
            'price_out' => number_format($model->getPriceOut(), 8, '.', ''),
            'in_unit' => $model->getInUnit(),
            'out_unit' => $model->getOutUnit(),
            'cache_price_in' => null !== $cachePrice ? number_format((float) $cachePrice, 8, '.', '') : null,
            'source' => 'model',
        ], $at);
    }

    /**
     * Bill a price the provider announced for a fixed date from that date on,
     * by the request's own time. The stored row only follows on the next seed
     * run, and a price sync can move early or late, so the stored price alone
     * would bill the wrong side around the date. A stored price that is
     * neither side of the step is an operator's or the sync's own value and is
     * billed as stored. `scheduled_step` records the step's date whenever the
     * billed price differs from the stored one.
     *
     * @param PriceSnapshot $snapshot
     *
     * @return PriceSnapshot
     */
    private static function withScheduledStep(Model $model, array $snapshot, \DateTimeInterface $at): array
    {
        $inForce = ScheduledPriceSteps::priceAt($model->getService(), $model->getProviderId(), [
            'priceIn' => (float) $snapshot['price_in'],
            'priceOut' => (float) $snapshot['price_out'],
            'cacheRead' => null !== $snapshot['cache_price_in'] ? (float) $snapshot['cache_price_in'] : null,
            'inUnit' => $snapshot['in_unit'],
            'outUnit' => $snapshot['out_unit'],
        ], $at);
        if (null === $inForce) {
            return $snapshot;
        }

        $stepped = $snapshot;
        $stepped['price_in'] = number_format($inForce['priceIn'], 8, '.', '');
        $stepped['price_out'] = number_format($inForce['priceOut'], 8, '.', '');
        $stepped['cache_price_in'] = null !== $inForce['cacheRead'] ? number_format($inForce['cacheRead'], 8, '.', '') : null;

        if ((float) $stepped['price_in'] === (float) $snapshot['price_in'] && (float) $stepped['price_out'] === (float) $snapshot['price_out']) {
            return $snapshot;
        }
        $stepped['scheduled_step'] = $inForce['effectiveFrom'];

        return $stepped;
    }
}
