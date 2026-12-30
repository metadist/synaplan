<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\Chat;
use App\Entity\File;
use App\Entity\ModerationBlock;
use App\Repository\ChatRepository;
use App\Repository\ModerationBlockRepository;
use App\Repository\ShareRepository;
use App\Service\File\FilePublicLinks;
use App\Service\File\OgImageService;
use App\Service\Iam\AuditLogWriter;
use App\Service\Iam\ResourceKind\ConversationKind;
use App\Service\Iam\ResourceKind\ResourceKindRegistry;
use Psr\Log\LoggerInterface;

/**
 * Takes content out of sharing after a report, and lets an operator undo it.
 *
 * A blocked chat loses its public link (the token is dropped, so a later
 * share gets a new address) and every share with people, groups or everyone.
 * A blocked file loses its public link. Both lose the older share of a
 * message's file ({@see MessageShareBlock}). The block row then keeps the owner
 * from sharing the same content again: {@see \App\Service\Chat\ChatActionPolicy::shareRefusal()},
 * {@see ConversationKind::assertShareable()} and {@see FilePublicLinks::open()}
 * refuse while it exists. The content itself stays with its owner.
 */
final readonly class ModerationBlocks
{
    public const AUDIT_REASON = 'moderation';

    public function __construct(
        private ModerationBlockRepository $blocks,
        private ChatRepository $chats,
        private ShareRepository $shares,
        private ResourceKindRegistry $kinds,
        private AuditLogWriter $audit,
        private OgImageService $ogImages,
        private FilePublicLinks $publicLinks,
        private MessageShareBlock $messageShares,
        private LoggerInterface $logger,
    ) {
    }

    public function blockChat(Chat $chat, ?int $reportId, int $operatorId): ModerationBlock
    {
        $chatId = (int) $chat->getId();
        if ($chat->isPublic() || null !== $chat->getShareToken()) {
            $chat->setIsPublic(false);
            $chat->setShareToken(null);
            $this->ogImages->deleteOgImage($chat);
            $chat->setOgImagePath(null);
            $this->chats->save($chat);
        }
        if ($chat->isProjectShared()) {
            $chat->shareWithProject(false);
            $this->chats->save($chat);
        }
        $this->revokeShares((string) $chatId, $operatorId);
        $this->messageShares->closeForChat($chatId);

        return $this->remember(ModerationBlock::CONTENT_TYPE_CHAT, $chatId, $chat->getUserId(), $reportId, $operatorId);
    }

    public function blockFile(File $file, ?int $reportId, int $operatorId): ModerationBlock
    {
        $this->publicLinks->close($file);
        $this->messageShares->closeForFile($file);

        return $this->remember(ModerationBlock::CONTENT_TYPE_FILE, (int) $file->getId(), $file->getUserId(), $reportId, $operatorId);
    }

    public function find(string $contentType, int $contentId): ?ModerationBlock
    {
        return $this->blocks->findFor($contentType, $contentId);
    }

    /** Lets the owner share the content again. Shares nothing by itself. */
    public function lift(ModerationBlock $block, int $operatorId): void
    {
        $this->blocks->remove($block);
        $this->audit->record(
            $operatorId,
            'moderation.unblock',
            $block->getContentType(),
            (string) $block->getContentId(),
            ['reportId' => $block->getReportId()],
        );
    }

    private function remember(string $contentType, int $contentId, int $ownerId, ?int $reportId, int $operatorId): ModerationBlock
    {
        $existing = $this->blocks->findFor($contentType, $contentId);
        if (null !== $existing) {
            return $existing;
        }
        $block = new ModerationBlock($contentType, $contentId, $ownerId, $reportId, $operatorId, date('Y-m-d H:i:s'));
        $this->blocks->save($block);
        $this->audit->record($operatorId, 'moderation.block', $contentType, (string) $contentId, ['reportId' => $reportId]);

        return $block;
    }

    private function revokeShares(string $chatId, int $operatorId): void
    {
        foreach ($this->shares->findForResource(ConversationKind::KEY, $chatId) as $share) {
            $subject = ['subjectType' => $share->getSubjectType(), 'subjectId' => $share->getSubjectId()];
            $this->shares->remove($share);
            $this->audit->record($operatorId, 'share.revoke', ConversationKind::KEY, $chatId, $subject + ['reason' => self::AUDIT_REASON]);
            try {
                $this->kinds->get(ConversationKind::KEY)->onShareChanged($chatId, $subject);
            } catch (\Throwable $e) {
                $this->logger->error('Cleanup after a moderation share revoke failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
            }
        }
    }
}
