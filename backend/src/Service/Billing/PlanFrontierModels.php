<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\AI\Credential\ChatReadinessService;
use App\Entity\Model;
use App\Model\ModelCatalog;
use App\Repository\ModelRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The frontier models a plan includes, for the plans answer: the chat
 * models of the frontier services that a person can pick, that this
 * installation can run and that the level reaches ({@see SeatModelPolicy}).
 * A model runs when its service is a provider this installation has and has
 * set up, and the provider has the model (a local model must be pulled; for
 * Ollama that alone decides). A service no provider answers for is named on
 * no card, though the picker lists its rows. The models of every other service are
 * in every plan, so a plan is told apart by these.
 *
 * The names come in the order a card shows them ({@see cardOrder()}): the
 * newest version of each model family first, so a client that shows a
 * few of them shows the current models and not the ones they replaced.
 * Null while the seat rule does not act: then a plan says nothing about
 * models.
 *
 * One answer lists every plan, so the chat rows are read once and kept
 * until {@see reset()}, which the container calls between requests.
 */
final class PlanFrontierModels implements ResetInterface
{
    private const CHAT_TAG = 'chat';

    /** The local provider, whose availability is decided per model. */
    private const OLLAMA = 'ollama';

    /** @var list<Model>|null the selectable, runnable chat rows of the frontier services */
    private ?array $rows = null;

    public function __construct(
        private readonly SeatModelPolicy $policy,
        private readonly ModelRepository $models,
        private readonly ChatReadinessService $readiness,
    ) {
    }

    public function reset(): void
    {
        $this->rows = null;
    }

    /**
     * The names of the frontier models the level reaches, in card order,
     * each once. Null while the seat rule does not act.
     *
     * @return list<string>|null
     */
    public function namesFor(string $level): ?array
    {
        if (!$this->policy->isActive()) {
            return null;
        }

        return self::cardOrder(array_values(array_filter(
            $this->frontierRows(),
            fn (Model $row): bool => $this->policy->levelReaches($level, $row),
        )));
    }

    /**
     * The names of the rows, each once, newest version of each family
     * first. A family is a name without its version numbers: "Claude
     * Fable 5.2" and "Claude Fable 5" are one family, and the newest is
     * the name that sorts last in natural order. Families come by the
     * highest output price of a row in them, then by name; the older
     * versions follow in the same order.
     *
     * @param list<Model> $rows
     *
     * @return list<string>
     */
    private static function cardOrder(array $rows): array
    {
        /** @var array<string, array{top: float, names: list<string>}> $families */
        $families = [];
        foreach ($rows as $row) {
            $name = $row->getName();
            $family = self::familyOf($name);
            $families[$family] ??= ['top' => $row->getPriceOut(), 'names' => []];
            $families[$family]['top'] = max($families[$family]['top'], $row->getPriceOut());
            if (!in_array($name, $families[$family]['names'], true)) {
                $families[$family]['names'][] = $name;
            }
        }
        foreach ($families as $key => $family) {
            usort($family['names'], static fn (string $a, string $b): int => strnatcasecmp($b, $a));
            $families[$key] = $family;
        }
        uasort($families, static fn (array $a, array $b): int => [$b['top'], $a['names'][0]] <=> [$a['top'], $b['names'][0]]);

        $newest = [];
        $older = [];
        foreach ($families as $family) {
            $newest[] = $family['names'][0];
            array_push($older, ...array_slice($family['names'], 1));
        }

        return [...$newest, ...$older];
    }

    /**
     * Whether a provider of this installation answers for the service. A
     * service no provider answers for runs nothing. Ollama is a provider
     * even when it is marked unavailable: it is marked so when its default
     * chat model is not pulled, and another pulled model still runs, which
     * the check of the model decides.
     *
     * @param array<string, bool> $availability provider → set up
     */
    private static function providerRuns(string $provider, array $availability): bool
    {
        if (!array_key_exists($provider, $availability)) {
            return false;
        }

        return self::OLLAMA === $provider || $availability[$provider];
    }

    /** The name without its version numbers, in lower case and single spaces. */
    private static function familyOf(string $name): string
    {
        $bare = (string) preg_replace('/\d+(?:\.\d+)*/', '', $name);

        return strtolower(trim((string) preg_replace('/\s+/', ' ', $bare)));
    }

    /** @return list<Model> */
    private function frontierRows(): array
    {
        if (null === $this->rows) {
            $availability = $this->readiness->providerAvailability();
            $this->rows = array_values(array_filter(
                $this->models->findActiveByTag(self::CHAT_TAG),
                fn (Model $model): bool => 1 === $model->getSelectable()
                    && null !== $this->policy->planOf($model)
                    && self::providerRuns(ModelCatalog::normalizeProvider($model->getService()), $availability)
                    && $this->readiness->modelAvailability($model->getService(), $model->getProviderId(), $availability)['available'],
            ));
        }

        return $this->rows;
    }
}
