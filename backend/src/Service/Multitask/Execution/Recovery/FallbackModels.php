<?php

declare(strict_types=1);

namespace App\Service\Multitask\Execution\Recovery;

use App\AI\Health\ModelAlternatives;
use App\Entity\Model;
use App\Repository\ModelRepository;
use App\Service\ModelConfigService;

/**
 * The models a step may try after its model failed.
 */
final readonly class FallbackModels
{
    /** Two more models at most: the person is waiting. */
    public const LIMIT = 2;

    private const CAPABILITY = 'CHAT';

    public function __construct(
        private ModelConfigService $config,
        private ModelRepository $models,
        private ModelAlternatives $alternatives,
    ) {
    }

    /**
     * Best first, two at most.
     *
     * A model of another provider comes before one of the provider that
     * failed: a provider that stalls stalls with all its models. Within each,
     * a model that costs no more than the person's own comes first, in
     * catalog order with the person's own model ahead; dearer models follow,
     * cheapest first, so a failed step does not quietly move to the most
     * expensive model.
     *
     * The failed model is tried again only when nothing else is there. When
     * it is not known and the person's own model is from the provider that
     * failed, the own model was most likely the one, so it goes last.
     *
     * `$features` names what the step needs. A candidate without one of them
     * is left out before the limit of two, so a text-only model is not
     * offered for a document that includes an image: the chat path would
     * replace it with the image model, which may be the one that just stalled.
     *
     * @param list<string> $features
     *
     * @return list<int> model ids
     */
    public function after(?int $userId, ?string $failedProvider, ?int $failedModelId, array $features = []): array
    {
        $ownId = $this->config->getDefaultModel(self::CAPABILITY, $userId) ?? 0;
        $own = $ownId > 0 ? $this->models->find($ownId) : null;
        $like = $own instanceof Model ? $own : (null !== $failedModelId && $failedModelId > 0 ? $this->models->find($failedModelId) : null);
        if (!$like instanceof Model) {
            return [];
        }

        $candidates = [];
        if ($own instanceof Model && $this->config->isConfiguredModelUsable($ownId)) {
            $candidates[$ownId] = $own;
        }
        foreach ($this->alternatives->usableLike($like, $userId, self::CAPABILITY) as $alternative) {
            $candidates[(int) $alternative->getId()] ??= $alternative;
        }
        if ([] !== $features) {
            $candidates = array_filter(
                $candidates,
                static function (Model $model) use ($features): bool {
                    foreach ($features as $feature) {
                        if (!$model->hasFeature($feature)) {
                            return false;
                        }
                    }

                    return true;
                },
            );
        }

        $failedProvider = null === $failedProvider ? null : strtolower($failedProvider);
        $last = $failedModelId;
        if (null === $last && null !== $failedProvider && isset($candidates[$ownId]) && $failedProvider === strtolower($candidates[$ownId]->getService())) {
            $last = $ownId;
        }

        $ordered = self::ordered($candidates, $last, $failedProvider, $like->getPriceOut());
        if (null !== $last && isset($candidates[$last]) && ([] === $ordered || $last !== $failedModelId)) {
            $ordered[] = $last;
        }

        return \array_slice($ordered, 0, self::LIMIT);
    }

    /**
     * @param array<int, Model> $candidates in catalog order, the person's own model first
     * @param int|null          $last       the model that is left out here
     * @param float             $ownPrice   output price of the person's own model
     *
     * @return list<int>
     */
    private static function ordered(array $candidates, ?int $last, ?string $failedProvider, float $ownPrice): array
    {
        $elsewhere = [];
        $elsewhereDearer = [];
        $sameProvider = [];
        $sameProviderDearer = [];
        foreach ($candidates as $id => $model) {
            if ($id === $last) {
                continue;
            }
            $price = $model->getPriceOut();
            $failedHere = null !== $failedProvider && strtolower($model->getService()) === $failedProvider;
            $dearer = $price > $ownPrice;
            if ($failedHere && $dearer) {
                $sameProviderDearer[$id] = $price;
            } elseif ($failedHere) {
                $sameProvider[] = $id;
            } elseif ($dearer) {
                $elsewhereDearer[$id] = $price;
            } else {
                $elsewhere[] = $id;
            }
        }
        asort($elsewhereDearer);
        asort($sameProviderDearer);

        return array_merge($elsewhere, array_keys($elsewhereDearer), $sameProvider, array_keys($sameProviderDearer));
    }
}
