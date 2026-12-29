<?php

declare(strict_types=1);

namespace App\Service\Project;

use App\Entity\Project;
use App\Entity\ProjectItem;
use App\Entity\User;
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
    public function __construct(private UserRepository $users)
    {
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
     * that names a currency gives the project its currency ({@see self::learn()}).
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
        // News without a currency is about the amount, in the currency the item has.
        $code = $amount && null !== $op->currency ? (null !== $own && $own !== $op->currency ? $op->currency : null) : $kept;
        if (!$text && $code === $kept) {
            return $op;
        }
        $detail = $text ? $op->fields['detail'] : $item?->getDetail();

        return $op->withFields([...$op->fields, 'detail' => ProjectCurrencyCode::detail($code, \is_string($detail) ? $detail : null)]);
    }

    /**
     * Whether the entry gives the amount of an item in another currency
     * than the one the item is in. A question under an answer shows the
     * new amount and no currency, so such a change is not put to the
     * person as a question.
     */
    public function changes(Project $project, ProjectBoardOp $op, ProjectItem $item): bool
    {
        if (null === $op->currency || !\array_key_exists('amount', $op->fields)) {
            return false;
        }
        $kept = ProjectCurrencyCode::ofDetail($item->getDetail()) ?? ProjectCurrencyCode::read($project->getCurrency());

        return null !== $kept && $kept !== $op->currency;
    }

    /**
     * Gives the project the currency of a cost that was written, when the
     * project has none of its own yet.
     */
    public function learn(Project $project, ProjectBoardOp $op): void
    {
        if (null === $op->currency || ProjectItem::KIND_COST !== $op->kind || !\array_key_exists('amount', $op->fields)) {
            return;
        }
        if (null === ProjectCurrencyCode::read($project->getCurrency())) {
            $project->setCurrency($op->currency);
        }
    }
}
