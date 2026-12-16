<?php

declare(strict_types=1);

namespace App\Service\Message;

use App\Entity\ContentReport;
use App\Entity\User;
use App\Repository\ContentReportRepository;
use App\Repository\UserRepository;
use App\Service\Email\InternalEmailService;
use App\Service\Moderation\ContentNotReportableException;
use App\Service\Moderation\OwnContentReportException;
use App\Service\Moderation\ReportTarget;
use App\Service\Moderation\ReportTargetResolver;
use Psr\Log\LoggerInterface;

/**
 * Content moderation: taking reports in, listing them, and account status.
 *
 * A report names a message or file; {@see ReportTargetResolver} works out the
 * rest on the server (whether it is feedback on an AI answer in the
 * reporter's own chat or content someone shared, and whose content it is).
 * The report is stored with a snapshot and the operator is notified.
 * Decisions on a report live in {@see \App\Service\Moderation\ModerationDecisionService}.
 */
final readonly class ContentModerationService
{
    /** @var list<string> */
    public const ALLOWED_CONTENT_TYPES = [
        ContentReport::CONTENT_TYPE_MESSAGE,
        ContentReport::CONTENT_TYPE_FILE,
    ];

    /**
     * Reasons for shared content, then the two that only fit an AI answer.
     *
     * @var list<string>
     */
    public const ALLOWED_REASONS = [
        'spam',
        'harassment',
        'hate_speech',
        'violence',
        'sexual_content',
        'csae', // child sexual abuse & exploitation
        'illegal',
        'other',
        'inaccurate',
        'harmful_advice',
    ];

    /** @var list<string> */
    public const ALLOWED_ACCOUNT_STATUSES = [
        User::ACCOUNT_STATUS_ACTIVE,
        User::ACCOUNT_STATUS_SUSPENDED,
        User::ACCOUNT_STATUS_BANNED,
    ];

    /** @var list<string> */
    public const ALLOWED_REPORT_STATUSES = [
        ContentReport::STATUS_OPEN,
        ContentReport::STATUS_REVIEWED,
        ContentReport::STATUS_ACTIONED,
        ContentReport::STATUS_DISMISSED,
    ];

    public const DETAILS_MAX = 2000;

    public function __construct(
        private ContentReportRepository $reportRepository,
        private UserRepository $userRepository,
        private ReportTargetResolver $targets,
        private InternalEmailService $emailService,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * File a report from inside the app. Returns the stored report, or the
     * reporter's open report on the same content (idempotent).
     *
     * @throws \InvalidArgumentException     for an unknown content type or reason
     * @throws ContentNotReportableException for content the reporter cannot see
     */
    public function report(User $reporter, string $contentType, int $contentId, string $reason, ?string $details): ContentReport
    {
        if (!in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)) {
            throw new \InvalidArgumentException('Invalid content type: '.$contentType);
        }
        self::assertReason($reason);

        $target = $this->targets->resolve($reporter, $contentType, $contentId);

        return $this->store($target, (int) $reporter->getId(), $reporter->getMail(), null, $reason, $details);
    }

    /**
     * File a report from the public page of a shared chat. The visitor may
     * have no account; then an address is optional and only used to tell them
     * the decision.
     *
     * @throws \InvalidArgumentException     for an unknown reason or an invalid address
     * @throws ContentNotReportableException for a link that is not public (any more)
     * @throws OwnContentReportException     when the reporter owns the chat
     */
    public function reportPublicChat(string $token, ?int $messageId, ?User $reporter, string $reason, ?string $details, ?string $email): ContentReport
    {
        self::assertReason($reason);
        $email = null !== $email ? trim($email) : '';
        if ('' !== $email && (mb_strlen($email) > 255 || false === filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw new \InvalidArgumentException('Invalid email address');
        }

        $target = $this->targets->resolvePublicChat($token, $messageId);
        if (null !== $reporter && $target->ownerId === (int) $reporter->getId()) {
            throw new OwnContentReportException();
        }
        if (null !== $reporter) {
            return $this->store($target, (int) $reporter->getId(), $reporter->getMail(), null, $reason, $details);
        }

        return $this->store($target, ContentReport::ANONYMOUS_REPORTER, '' === $email ? null : $email, '' === $email ? null : $email, $reason, $details);
    }

    private static function assertReason(string $reason): void
    {
        if (!in_array($reason, self::ALLOWED_REASONS, true)) {
            throw new \InvalidArgumentException('Invalid reason: '.$reason);
        }
    }

    private function store(ReportTarget $target, int $reporterId, ?string $notifyAddress, ?string $storedEmail, string $reason, ?string $details): ContentReport
    {
        if (ContentReport::ANONYMOUS_REPORTER !== $reporterId) {
            $existing = $this->reportRepository->findOpenByReporter($reporterId, $target->contentType, $target->contentId);
            if (null !== $existing) {
                $this->logger->info('Duplicate content report ignored', ['reporter_id' => $reporterId, 'report_id' => $existing->getId()]);

                return $existing;
            }
        }

        $trimmed = null !== $details ? trim($details) : '';
        $report = new ContentReport();
        $report->setReporterId($reporterId)
            ->setReporterEmail($storedEmail)
            ->setKind($target->kind)
            ->setContentType($target->contentType)
            ->setContentId($target->contentId)
            ->setChatId($target->chatId)
            ->setReportedUserId($target->ownerId)
            ->setReason($reason)
            ->setDetails('' === $trimmed ? null : mb_substr($trimmed, 0, self::DETAILS_MAX))
            ->setSnapshot($target->snapshot)
            ->setStatus(ContentReport::STATUS_OPEN)
            ->setCreated(date('Y-m-d H:i:s'));
        $this->reportRepository->save($report);

        $owner = null !== $target->ownerId ? $this->userRepository->find($target->ownerId) : null;
        $this->emailService->sendModerationReportEmail([
            'id' => (int) $report->getId(),
            'kind' => $report->getKind(),
            'contentType' => $report->getContentType(),
            'contentId' => $report->getContentId(),
            'reason' => $report->getReason(),
            'details' => $report->getDetails(),
            'reporterId' => $reporterId,
            'reporterEmail' => $notifyAddress,
            'reportedUserId' => $target->ownerId,
            'reportedUserEmail' => $owner?->getMail(),
            'created' => $report->getCreated(),
        ]);

        $this->logger->info('Content report created', [
            'report_id' => $report->getId(),
            'kind' => $report->getKind(),
            'reporter_id' => $reporterId,
            'reported_user_id' => $target->ownerId,
        ]);

        return $report;
    }

    /**
     * @return array{reports: ContentReport[], total: int}
     */
    public function listReports(?string $status, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        return [
            'reports' => $this->reportRepository->findFiltered($status, $perPage, $offset),
            'total' => $this->reportRepository->countFiltered($status),
        ];
    }

    public function updateReportStatus(ContentReport $report, string $status, int $adminId): ContentReport
    {
        if (!in_array($status, self::ALLOWED_REPORT_STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid report status: '.$status);
        }

        $report->setStatus($status)
            ->setReviewedBy($adminId)
            ->setReviewedAt(date('Y-m-d H:i:s'));

        $this->reportRepository->save($report);

        return $report;
    }

    public function setAccountStatus(User $user, string $status): User
    {
        if (!in_array($status, self::ALLOWED_ACCOUNT_STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid account status: '.$status);
        }

        $user->setAccountStatus($status);
        $this->userRepository->save($user);

        $this->logger->info('User account status changed', [
            'user_id' => $user->getId(),
            'status' => $status,
        ]);

        return $user;
    }
}
