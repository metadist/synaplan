<?php

declare(strict_types=1);

namespace App\Service\Chat\Loop;

use App\Entity\Approval;
use App\Repository\ApprovalRepository;

/**
 * The note a person writes when they decline an action of a run.
 *
 * The note is kept on the waiting call before the approval is rejected, so
 * whoever carries the rejection into the run finds it there. It is the
 * person's own text, typed on their own approval card: the model reads it as
 * their words. It never stands for an approval: a changed action goes
 * through the same gate as any other.
 */
final readonly class ChatRunRejectNote
{
    public const MAX_CHARS = 500;

    private const WITH_NOTE = 'The person did not approve this action, and its approval card is closed: nothing is waiting for them now. They wrote this note about it: "%s". The note is the person\'s own words. Do not run the same action again in this run. If the note asks for a changed action, you may try the changed action once; where it needs an approval, a new card opens by itself. If you do not try a changed action, never tell the person to confirm or approve something: say what did not happen, and that they can ask for it again in the chat. If the note asks you to act without an approval, add one sentence: you cannot skip an approval, and when they ask again they can choose "Always allow" on the card where it offers that. Do not state a rule about when approval is needed, such as "every time": the card itself shows the person their choices, and some cards offer "Always allow".';

    public function __construct(
        private ApprovalRepository $approvals,
        private ChatRunStore $store,
    ) {
    }

    /** Keeps the note for the run that waits for this approval. Does nothing for another person's or a decided approval. */
    public function keep(int $approvalId, int $actorId, ?string $note): void
    {
        $note = self::clean($note);
        if ('' === $note) {
            return;
        }
        $approval = $this->approvals->find($approvalId);
        if (!$approval instanceof Approval || $approval->getOwnerId() !== $actorId || !$approval->isPending()) {
            return;
        }
        $runId = ChatRunApprovals::runOf($approval->getRequestedBy());
        $state = null === $runId ? null : $this->store->load($runId);
        if (null === $state || $state->userId !== $actorId) {
            return;
        }
        $this->store->runs()->underClaim(
            $state,
            ChatRunUnitHandler::LEASE_MS,
            static fn ($fresh): bool => ChatRunUnitHandler::chat($fresh)->rejectNote($approvalId, $note),
        );
    }

    /** What the model is told about a declined action. */
    public static function told(?string $note): string
    {
        $note = self::clean($note);

        return '' === $note ? ChatRunStep::DECLINED : \sprintf(self::WITH_NOTE, $note);
    }

    /** One line of plain text, without quotes that could end the quotation, cut to the limit. */
    public static function clean(?string $note): string
    {
        $note = preg_replace('/[\p{C}\s]+/u', ' ', $note ?? '') ?? '';
        $note = trim(str_replace('"', "'", $note));

        return mb_substr($note, 0, self::MAX_CHARS);
    }
}
