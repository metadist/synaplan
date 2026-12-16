<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Chat;
use App\Entity\ContentReport;
use App\Entity\File;
use App\Entity\ModerationBlock;
use App\Repository\ChatRepository;
use App\Repository\ContentReportRepository;
use App\Repository\FileRepository;
use Psr\Log\LoggerInterface;

/**
 * An operator's decision on a report.
 *
 * - remove: shared content only. The chat or file leaves sharing for good
 *   ({@see ModerationBlocks}); every open report on the same content closes
 *   with it; each reporter and the owner (with the reason and the operator's
 *   note) are told.
 * - dismiss: no violation. A reporter of shared content is told.
 * - review: feedback on an AI answer was read and used. Nobody is told:
 *   there is nobody else involved and nothing to decide against.
 * - restore: lifts the block of removed content; the owner is told they may
 *   share it again.
 */
final readonly class ModerationDecisionService
{
    public const DECISION_REMOVE = 'remove';
    public const DECISION_DISMISS = 'dismiss';
    public const DECISION_REVIEW = 'review';

    /** @var list<string> */
    public const DECISIONS = [self::DECISION_REMOVE, self::DECISION_DISMISS, self::DECISION_REVIEW];

    public const NOTE_MAX = 2000;

    public function __construct(
        private ContentReportRepository $reports,
        private ChatRepository $chats,
        private FileRepository $files,
        private ModerationBlocks $blocks,
        private ModerationNotifier $notifier,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws \InvalidArgumentException for an unknown decision, or one that does not fit the report
     * @throws \DomainException          when the reported content no longer exists
     */
    public function decide(ContentReport $report, string $decision, ?string $note, int $operatorId): ContentReport
    {
        $note = null !== $note ? trim($note) : '';
        $note = '' === $note ? null : mb_substr($note, 0, self::NOTE_MAX);

        return match ($decision) {
            self::DECISION_REMOVE => $this->remove($report, $note, $operatorId),
            self::DECISION_DISMISS => $this->close($report, ContentReport::STATUS_DISMISSED, $note, $operatorId, $report->isSharedContent()),
            self::DECISION_REVIEW => $this->close($report, ContentReport::STATUS_REVIEWED, $note, $operatorId, false),
            default => throw new \InvalidArgumentException('Decision must be one of: '.implode(', ', self::DECISIONS)),
        };
    }

    /**
     * @throws \DomainException when the content is not blocked
     */
    public function restore(ContentReport $report, int $operatorId): ContentReport
    {
        $block = $report->isSharedContent() ? $this->blocks->find($this->blockType($report), $this->blockId($report)) : null;
        if (null === $block) {
            throw new \DomainException('This content is not removed from sharing.');
        }
        $this->blocks->lift($block, $operatorId);
        $report->setAction(ContentReport::ACTION_CONTENT_RESTORED)
            ->setReviewedBy($operatorId)
            ->setReviewedAt(date('Y-m-d H:i:s'));
        if ($this->notifier->notifyOwnerRestored($block)) {
            $report->setNotifiedAt(date('Y-m-d H:i:s'));
        }
        $this->reports->save($report);

        return $report;
    }

    /** Whether the content this report points at is removed from sharing now. */
    public function isBlocked(ContentReport $report): bool
    {
        return $report->isSharedContent() && null !== $this->blocks->find($this->blockType($report), $this->blockId($report));
    }

    private function remove(ContentReport $report, ?string $note, int $operatorId): ContentReport
    {
        if (!$report->isSharedContent()) {
            throw new \InvalidArgumentException("Feedback on an AI answer in the reporter's own chat has nothing to remove. Mark it reviewed or dismiss it.");
        }

        $ownerId = $this->block($report, $operatorId);
        $siblings = $this->reports->findOpenSharedFor(
            ContentReport::CONTENT_TYPE_FILE === $report->getContentType() ? null : $report->getChatId(),
            ContentReport::CONTENT_TYPE_FILE === $report->getContentType() ? $report->getContentId() : null,
        );
        $all = [$report];
        foreach ($siblings as $sibling) {
            if ($sibling->getId() !== $report->getId()) {
                $all[] = $sibling;
            }
        }

        $now = date('Y-m-d H:i:s');
        foreach ($all as $each) {
            $each->setStatus(ContentReport::STATUS_ACTIONED)
                ->setAction(ContentReport::ACTION_CONTENT_REMOVED)
                ->setDecisionNote($note)
                ->setReviewedBy($operatorId)
                ->setReviewedAt($now);
            if ($this->notifier->notifyReporter($each, true)) {
                $each->setNotifiedAt($now);
            }
            $this->reports->save($each);
        }
        if ($this->notifier->notifyOwnerRemoved($report, $ownerId)) {
            $report->setNotifiedAt($now);
            $this->reports->save($report);
        }
        $this->logger->info('Reported content removed from sharing', [
            'report_id' => $report->getId(),
            'closed_reports' => count($all),
            'operator_id' => $operatorId,
        ]);

        return $report;
    }

    /** @return int the owner of the blocked content */
    private function block(ContentReport $report, int $operatorId): int
    {
        if (ContentReport::CONTENT_TYPE_FILE === $report->getContentType()) {
            $file = $this->files->find($report->getContentId());
            if (!$file instanceof File) {
                throw new \DomainException('The reported file no longer exists.');
            }

            return $this->blocks->blockFile($file, $report->getId(), $operatorId)->getOwnerId();
        }

        $chat = null !== $report->getChatId() ? $this->chats->find($report->getChatId()) : null;
        if (!$chat instanceof Chat) {
            throw new \DomainException('The reported chat no longer exists.');
        }

        return $this->blocks->blockChat($chat, $report->getId(), $operatorId)->getOwnerId();
    }

    private function close(ContentReport $report, string $status, ?string $note, int $operatorId, bool $tellReporter): ContentReport
    {
        $now = date('Y-m-d H:i:s');
        $report->setStatus($status)
            ->setAction(null)
            ->setDecisionNote($note)
            ->setReviewedBy($operatorId)
            ->setReviewedAt($now);
        if ($tellReporter && $this->notifier->notifyReporter($report, false)) {
            $report->setNotifiedAt($now);
        }
        $this->reports->save($report);

        return $report;
    }

    private function blockType(ContentReport $report): string
    {
        return ContentReport::CONTENT_TYPE_FILE === $report->getContentType() ? ModerationBlock::CONTENT_TYPE_FILE : ModerationBlock::CONTENT_TYPE_CHAT;
    }

    private function blockId(ContentReport $report): int
    {
        return ContentReport::CONTENT_TYPE_FILE === $report->getContentType() ? $report->getContentId() : (int) $report->getChatId();
    }
}
