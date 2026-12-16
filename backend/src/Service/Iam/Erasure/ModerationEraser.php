<?php

declare(strict_types=1);

namespace App\Service\Iam\Erasure;

use App\Entity\ContentReport;
use App\Entity\ModerationBlock;
use App\Repository\ContentReportRepository;
use App\Repository\ModerationBlockRepository;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Moderation records that hold the person's content or name them.
 *
 * A report keeps a copy of the reported text. Reports on the person's own
 * content and their feedback on answers in their own chats go with the
 * account, and so do the blocks on their content. A report they filed on
 * someone else's content stays for the operator, without the reporter.
 */
#[AsTaggedItem(priority: 158)]
final readonly class ModerationEraser implements UserDataEraserInterface
{
    public function __construct(
        private ContentReportRepository $reports,
        private ModerationBlockRepository $blocks,
    ) {
    }

    public function erase(UserErasure $erasure): void
    {
        $this->reports->eraseForUser($erasure->userId);
        $this->blocks->deleteByOwner($erasure->userId);
    }

    public static function covers(): array
    {
        return [ContentReport::class, ModerationBlock::class];
    }
}
