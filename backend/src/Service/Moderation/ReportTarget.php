<?php

declare(strict_types=1);

namespace App\Service\Moderation;

use App\Entity\ContentReport;

/**
 * What a report points at, resolved on the server: the client only names a
 * content type and id, it never says whose content it is or what kind of
 * report it makes.
 */
final readonly class ReportTarget
{
    public function __construct(
        public string $kind,
        public string $contentType,
        public int $contentId,
        public ?int $chatId,
        public ?int $ownerId,
        public string $snapshot,
    ) {
    }

    public function isSharedContent(): bool
    {
        return ContentReport::KIND_SHARED_CONTENT === $this->kind;
    }
}
