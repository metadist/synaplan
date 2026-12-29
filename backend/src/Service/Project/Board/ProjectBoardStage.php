<?php

declare(strict_types=1);

namespace App\Service\Project\Board;

use App\Entity\ProjectItem;

/**
 * Decides whether an extracted statement is written to the board at once
 * or only proposed (`05` §3). The code decides, not the prompt: the model
 * says where a statement comes from, and that is checked against the
 * person's own message.
 *
 * Written (stage 1) is only what the person said plainly in the message of
 * this turn, in their own words: the quote the model names must stand in
 * that message, the title must be made of its words, an amount must stand
 * in it, and news about an item must name that item
 * ({@see ProjectBoardEvidence}). A reply to a question the assistant asked
 * back is the person's word as well, however short. Everything else is a proposal: what the
 * assistant derived or suggested, what the person hedged, every decision,
 * every estimated cost and every "this is done". What comes from a file,
 * or from text the person pasted into the message, is "to confirm".
 */
final class ProjectBoardStage
{
    public const WRITTEN = 1;
    public const PROPOSED = 2;
    /** From outside the chat: a file, later a mail or a watch. */
    public const TO_CONFIRM = 3;

    private function __construct()
    {
    }

    /**
     * @param ProjectItem|null $target       the item of the board the statement is about, for news and a yes
     * @param bool             $onlyProposal the board shows the person exactly one proposal, so a bare "yes" can only mean that one
     * @param list<string>     $replies      what the person replied when the assistant asked them back; each is part of the message
     */
    public static function of(ProjectBoardOp $op, string $message, ?ProjectItem $target = null, bool $onlyProposal = false, array $replies = []): int
    {
        if (ProjectBoardOp::FROM_FILE === $op->from) {
            return self::TO_CONFIRM;
        }
        if (ProjectBoardOp::FROM_MESSAGE !== $op->from
            || ProjectBoardOp::SAID_STATED !== $op->said
            || ProjectBoardOp::DONE === $op->op) {
            return self::PROPOSED;
        }
        $own = ProjectBoardEvidence::own($message);
        $accepting = ProjectItem::STATE_PROPOSED === $target?->getState();
        $bareYes = $accepting && $onlyProposal && ProjectBoardEvidence::isShort($own);
        if (!ProjectBoardEvidence::quoted($op->quote, $own, $bareYes ? 1 : 2) && !ProjectBoardEvidence::isReply($op->quote, $replies)) {
            // The words are there, but inside a passage the person pasted.
            return ProjectBoardEvidence::quoted($op->quote, $message) ? self::TO_CONFIRM : self::PROPOSED;
        }
        if ($accepting) {
            return $bareYes || ProjectBoardEvidence::mentions($target->getTitle(), $own) ? self::WRITTEN : self::PROPOSED;
        }

        return self::proven($op, $own, $target) ? self::WRITTEN : self::PROPOSED;
    }

    /** Whether the person's own words carry the statement, beyond the quote. */
    private static function proven(ProjectBoardOp $op, string $own, ?ProjectItem $target): bool
    {
        // The kind of the item on the board counts, not the kind the model names.
        if (ProjectItem::KIND_DECISION === ($target?->getKind() ?? $op->kind) || true === ($op->fields['estimated'] ?? false)) {
            return false;
        }
        if (null !== $target && !ProjectBoardEvidence::mentions($target->getTitle(), $own)) {
            return false;
        }
        $title = $op->fields['title'] ?? null;
        if (\is_string($title) ? !ProjectBoardEvidence::covers($title, $own) : null === $target) {
            return false;
        }

        return !isset($op->fields['amount']) || ProjectBoardEvidence::amount($op->fields['amount'], $own);
    }
}
