<?php

declare(strict_types=1);

namespace App\Service\Tool;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\Message;
use App\Realtime\Channel\UserChannel;
use App\Realtime\Publisher\RealtimePublisherInterface;
use App\Repository\ApprovalRepository;
use App\Repository\ChatRepository;
use App\Repository\MessageRepository;
use App\Repository\UserRepository;
use App\Service\Chat\Loop\ChatRunEnd;
use App\Service\Chat\Shared\SharedChats;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Continues a chat turn after one of its approvals is decided (Q1).
 *
 * Approving a chat approval runs the tool in a worker, but the thread stayed
 * silent: no follow-up message, nothing for an open chat to refresh on. This
 * service appends exactly one plain-language assistant message to the thread
 * and publishes {@see EVENT_CHAT_CONTINUED} so the open chat reloads it.
 * Approving from the chat card and from the Approvals inbox behave the same
 * (J-TL-1, J-TL-2) because both paths end here.
 *
 * The message is persisted WITHOUT flushing: the caller calls {@see save()}
 * right after, and that flush persists both rows atomically. A worker retry
 * before the flush re-runs cleanly (nothing was written); after it the
 * approval is no longer APPROVED/PENDING so the caller returns early.
 * The realtime event is returned as a closure the caller runs AFTER the
 * approval save (publish-after-commit: subscribers reload messages that
 * must already be committed).
 *
 * In a chat several people write in now, the tool does not run any more, and
 * the message says no more than that: what was asked for, and what came of
 * it, is not for the others.
 *
 * A chat can be deleted while the tool runs. The approval then keeps how it
 * ended, and nothing is written into the chat.
 */
final readonly class ChatApprovalContinuationService
{
    public const EVENT_CHAT_CONTINUED = 'approval.chat_continued';

    public const OUTCOME_ARGS_LOST = 'args_lost';
    public const OUTCOME_EXECUTED = 'executed';
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_NOT_ACCEPTED = 'not_accepted';
    public const OUTCOME_REJECTED = 'rejected';
    public const OUTCOME_UNSUPPORTED = 'unsupported';

    public function __construct(
        private MessageRepository $messages,
        private ChatRepository $chats,
        private UserRepository $users,
        private TranslatorInterface $translator,
        private RealtimePublisherInterface $publisher,
        private ChatApprovalAnswer $answers,
        private SharedChats $shared,
        private ApprovalRepository $approvals,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Whether the chat this approval was asked for in is deleted. `chat:0` was
     * asked for without a message, so nothing of it can be gone.
     */
    public function isChatDeleted(Approval $approval): bool
    {
        $messageId = self::messageOf($approval);

        return null !== $messageId && null === $this->chats->idOfMessage($messageId);
    }

    /**
     * Stores the decided approval together with what {@see continueChat()}
     * wrote. The chat's row is held first, as its deletion does it, so either
     * the deletion waits and takes both along, or it was first.
     *
     * @return bool false when the chat was deleted meanwhile: only the outcome of the approval is stored then
     */
    public function save(Approval $approval): bool
    {
        $messageId = self::messageOf($approval);
        $chatId = null === $messageId ? 0 : $this->chats->idOfMessage($messageId);
        if (0 === $chatId) {
            $this->approvals->save($approval);

            return true;
        }
        $saved = null !== $chatId && $this->em->getConnection()->transactional(function () use ($approval, $chatId): bool {
            if (!$this->chats->lockForWrite($chatId)) {
                return false;
            }
            $this->approvals->save($approval);

            return true;
        });
        if (!$saved) {
            // Nothing written for the deleted chat may go along with a later flush.
            $this->em->clear();
            $this->approvals->saveOutcome($approval, ofDeletedChat: true);
        }

        return $saved;
    }

    /** Whether several people write in the chat this approval was asked for in. */
    public function isForSharedChat(Approval $approval): bool
    {
        return $this->shared->countsId($this->trigger($approval)?->getChatId());
    }

    /**
     * @param self::OUTCOME_* $outcome
     *
     * @return (callable(): void)|null announcer to run after the approval save, or null when the approval is not a continuable chat approval
     */
    public function continueChat(Approval $approval, string $outcome, ?string $detail, ?string $result = null): ?callable
    {
        // The objects loaded before the tool ran do not know that the chat is gone.
        $trigger = $this->isChatDeleted($approval) ? null : $this->trigger($approval);
        $chatId = $trigger?->getChatId();
        if (null === $trigger || null === $chatId || $chatId <= 0) {
            return null;
        }
        $chat = $this->chats->find($chatId);
        // Ownership is checked against the chat we write to, not the trigger
        // message: message authors can differ from the chat owner (e.g. human
        // operator messages in widget chats), while the follow-up must only
        // ever land in the approval owner's own thread.
        if (null === $chat || $chat->getUserId() !== $approval->getOwnerId()) {
            return null;
        }
        $owner = $this->users->find($approval->getOwnerId());
        $locale = null !== $owner ? $owner->getLocale() : 'en';

        $shared = $this->shared->counts($chat);
        $answeredInPlace = self::OUTCOME_EXECUTED === $outcome
            && !$shared
            && null !== $result
            && str_starts_with($approval->getTool(), 'mcp:')
            && $this->answers->complete($trigger, $approval, $result);

        if (!$answeredInPlace) {
            $this->appendFollowUp($approval, $chat, $trigger, $shared && self::OUTCOME_REJECTED !== $outcome
                ? ChatRunEnd::ChatShared->sentence($locale)
                : $this->text($outcome, $approval, $detail, $locale));
        }

        $ownerId = $approval->getOwnerId();
        $approvalId = $approval->getId();

        return function () use ($ownerId, $approvalId, $chatId, $outcome): void {
            $this->publisher->publish(
                new UserChannel($ownerId),
                self::EVENT_CHAT_CONTINUED,
                [
                    'approvalId' => $approvalId,
                    'chatId' => $chatId,
                    'outcome' => $outcome,
                ],
            );
        };
    }

    /** The message whose turn asked for the approval, or null when no chat asked for it. */
    private function trigger(Approval $approval): ?Message
    {
        $messageId = self::messageOf($approval);

        return null !== $messageId ? $this->messages->find($messageId) : null;
    }

    private static function messageOf(Approval $approval): ?int
    {
        $reference = ApprovalReference::parse($approval->getRequestedBy());

        return ApprovalReference::KIND_CHAT === $reference->kind && $reference->messageId > 0 ? $reference->messageId : null;
    }

    private function appendFollowUp(Approval $approval, Chat $chat, Message $trigger, string $text): void
    {
        $followUp = new Message();
        $followUp->setUserId($approval->getOwnerId());
        $followUp->setChat($chat);
        $followUp->setText($text);
        $followUp->setDirection('OUT');
        $followUp->setStatus('complete');
        $followUp->setMessageType($trigger->getMessageType());
        $followUp->setTopic($trigger->getTopic());
        $followUp->setLanguage($trigger->getLanguage());
        $followUp->setTrackingId(time());
        $followUp->setUnixTimestamp(time());
        $followUp->setDateTime(date('YmdHis'));
        $followUp->setProviderIndex('SYNA_APPROVAL');
        $followUp->setFile(0);
        $this->messages->save($followUp, false);
    }

    /**
     * @param self::OUTCOME_* $outcome
     */
    private function text(string $outcome, Approval $approval, ?string $detail, string $locale): string
    {
        $preview = ApprovalArgsRedactor::withoutMore(trim((string) $approval->getPreview()));
        if ('' === $preview) {
            $preview = $approval->getTool();
        }
        $detail = null !== $detail ? trim($detail) : '';

        return match ($outcome) {
            self::OUTCOME_EXECUTED => '' !== $detail
                ? $this->translator->trans('approval.chat_followup.executed_with_result', ['%preview%' => $preview, '%result%' => $detail], 'approvals', $locale)
                : $this->translator->trans('approval.chat_followup.executed', ['%preview%' => $preview], 'approvals', $locale),
            self::OUTCOME_FAILED => '' !== $detail
                ? $this->translator->trans('approval.chat_followup.failed', ['%preview%' => $preview, '%reason%' => $detail], 'approvals', $locale)
                : $this->translator->trans('approval.chat_followup.failed_generic', ['%preview%' => $preview], 'approvals', $locale),
            self::OUTCOME_ARGS_LOST => $this->translator->trans('approval.chat_followup.args_lost', ['%preview%' => $preview], 'approvals', $locale),
            self::OUTCOME_NOT_ACCEPTED => $this->translator->trans('approval.chat_followup.not_accepted', ['%preview%' => $preview], 'approvals', $locale),
            self::OUTCOME_REJECTED => $this->translator->trans('approval.chat_followup.rejected', [], 'approvals', $locale),
            default => $this->translator->trans('approval.chat_followup.unsupported', ['%preview%' => $preview], 'approvals', $locale),
        };
    }
}
