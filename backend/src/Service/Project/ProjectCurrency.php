<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
use App\Repository\ProjectRepository;
use App\Repository\UserRepository;
use App\Service\Project\Board\ProjectBoardOp;

/**
 * The currency of a project's costs (owner, 2026-12-29).
 *
 * A project has its own currency from the first cost that names one, in a
 * file or in a message, or from the person on the project page. Until then
 * the costs read in the currency the owner's account language stands for.
 * Nothing is converted. A later cost in another currency keeps its amount
 * and names its currency at the start of its detail
 * ({@see ProjectCurrencyCode}).
 */
final readonly class ProjectCurrency
{
    /**
     * Key in the `before` of a log row: the currency the project took with
     * that change, having had none of its own. Undoing the change takes
     * the currency back ({@see self::forget()}).
     */
    public const LEARNED = 'currencyLearned';

    public function __construct(private UserRepository $users, private ProjectRepository $projects)
    {
    }

    /**
     * Holds the project's row until the transaction ends and reads its
     * currency as stored now. The project a writer was handed is as old
     * as the model call before it: the person or another answer may have
     * set the currency since.
     */
    public function hold(Project $project): void
    {
        $project->setCurrency($this->projects->lockedCurrency((int) $project->getId()));
    }

    /** The currency the project's costs are shown in. */
    public function of(Project $project): string
    {
        $own = ProjectCurrencyCode::read($project->getCurrency());
        if (null !== $own) {
            return $own;
        }
        $owner = $this->users->find($project->getUserId());

        return ProjectCurrencyCode::ofLanguage($owner instanceof User ? $owner->getPreferredLanguage() : null);
    }

    /** The currency of one cost: the one its detail names, else the project's. */
    public static function ofItem(ProjectItem $item, string $ofProject): string
    {
        return ProjectCurrencyCode::ofDetail($item->getDetail()) ?? $ofProject;
    }

    /**
     * The entry as it is written: a cost whose amount is in another
     * currency than the project's says so in its detail. Before the
     * project has a currency of its own no cost is marked: the first one
     * that names a currency gives the project its currency ({@see self::learns()}).
     *
     * @param ProjectItem|null $item the item the entry brings news about
     */
    public function noted(Project $project, ProjectBoardOp $op, ?ProjectItem $item = null): ProjectBoardOp
    {
        if (ProjectItem::KIND_COST !== $op->kind || (null !== $item && ProjectItem::KIND_COST !== $item->getKind())) {
            return $op;
        }
        $amount = \array_key_exists('amount', $op->fields);
        $text = \array_key_exists('detail', $op->fields);
        if (!$amount && !$text) {
            return $op;
        }
        $kept = ProjectCurrencyCode::ofDetail($item?->getDetail());
        $own = ProjectCurrencyCode::read($project->getCurrency());
        $code = match (true) {
            // News without a currency is about the amount, in the currency the item has. A currency the item
            // names already stays named: the project may be in it today and in another one tomorrow.
            !$amount || null === $op->currency || $op->currency === $kept => $kept,
            null !== $own && $own !== $op->currency => $op->currency,
            default => null,
        };
        if (!$text && $code === $kept) {
            return $op;
        }
        $detail = $text ? $op->fields['detail'] : $item?->getDetail();

        return $op->withFields([...$op->fields, 'detail' => ProjectCurrencyCode::detail($code, \is_string($detail) ? $detail : null)]);
    }

    /**
     * Whether the entry gives the amount of an item in another currency
     * than the one the item reads in: its own, else the project's, which
     * is the account language's before the project has one. A question
     * under an answer shows the new amount and no currency, so such a
     * change is not put to the person as a question.
     */
    public function changes(Project $project, ProjectBoardOp $op, ProjectItem $item): bool
    {
        if (null === $op->currency || !\array_key_exists('amount', $op->fields)) {
            return false;
        }

        return self::ofItem($item, $this->of($project)) !== $op->currency;
    }

    /**
     * The currency the project takes when this entry is written: the one
     * of a cost with an amount, while the project has none of its own.
     */
    public function learns(Project $project, ProjectBoardOp $op): ?string
    {
        if (ProjectItem::KIND_COST !== $op->kind || !\array_key_exists('amount', $op->fields)) {
            return null;
        }

        return null === ProjectCurrencyCode::read($project->getCurrency()) ? $op->currency : null;
    }

    /**
     * The `before` of the log row of a change the project takes its
     * currency with.
     *
     * @param array<string, mixed>|null $before
     *
     * @return array<string, mixed>|null
     */
    public static function logged(?string $learned, ?array $before): ?array
    {
        return null === $learned ? $before : [...($before ?? []), self::LEARNED => $learned];
    }

    /**
     * Takes back the currency the project took with a change that is
     * undone. A currency that was set since stays.
     *
     * @param array<string, mixed>|null $before the `before` of the undone change's log row
     */
    public function forget(Project $project, ?array $before): void
    {
        $learned = $before[self::LEARNED] ?? null;
        if (\is_string($learned) && $learned === $project->getCurrency()) {
            $project->setCurrency(null);
        }
    }
}
