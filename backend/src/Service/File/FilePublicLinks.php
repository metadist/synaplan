<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use App\Entity\FileLink;
use App\Entity\ModerationBlock;
use App\Repository\FileLinkRepository;
use App\Repository\FileRepository;
use App\Repository\ModerationBlockRepository;
use App\Service\Moderation\ContentBlockedException;

/**
 * Public links to a person's files. Only the owner opens, reads or revokes
 * a file's link; anyone with the token reads the file until the link ends.
 * A link whose file is gone or changed hands serves nothing and is
 * removed the first time someone opens it. A file an operator removed from
 * sharing after a report gets no new link ({@see ModerationBlock}).
 */
final readonly class FilePublicLinks
{
    public const PATH = '/api/v1/public/files/';
    public const MAX_DAYS = 365;

    private const TOKEN_BYTES = 32;
    private const DAY = 86400;

    public function __construct(
        private FileLinkRepository $links,
        private FileRepository $files,
        private string $frontendUrl,
        private string $appUrl,
        private ModerationBlockRepository $blocks,
    ) {
    }

    /**
     * Opens a new link to the file, replacing the one it had.
     *
     * @param int $days 1 to MAX_DAYS; 0 for a link without an end
     *
     * @throws ContentBlockedException when an operator removed the file from sharing
     */
    public function open(File $file, int $days): FileLink
    {
        if ($this->isBlocked($file)) {
            throw ContentBlockedException::file();
        }
        $now = time();
        $days = max(0, min(self::MAX_DAYS, $days));
        $link = new FileLink(
            (int) $file->getId(),
            $file->getUserId(),
            bin2hex(random_bytes(self::TOKEN_BYTES)),
            0 === $days ? null : $now + $days * self::DAY,
            $now,
        );
        $this->links->replace($link);

        return $link;
    }

    /** Whether an operator removed this file from sharing after a report. */
    public function isBlocked(File $file): bool
    {
        return $this->blocks->isBlocked(ModerationBlock::CONTENT_TYPE_FILE, (int) $file->getId());
    }

    public function current(File $file): ?FileLink
    {
        $link = $this->links->findForFile((int) $file->getId());

        return null !== $link && $link->getUserId() === $file->getUserId() ? $link : null;
    }

    public function close(File $file): void
    {
        $this->links->removeForFile((int) $file->getId());
    }

    /** The file a token opens now, or null when the link is unknown, ended, or its file is gone. */
    public function resolve(string $token): ?File
    {
        if (1 !== preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $link = $this->links->findByToken($token);
        if (null === $link || $link->isExpired(time())) {
            return null;
        }
        $file = $this->files->find($link->getFileId());
        if (!$file instanceof File || $file->getUserId() !== $link->getUserId()) {
            // The file is gone or changed hands: the link ends with it.
            $this->links->removeForFile($link->getFileId());

            return null;
        }

        return $file;
    }

    /** The path of a link, relative to the origin that serves the API. */
    public static function path(FileLink $link): string
    {
        return self::PATH.$link->getToken();
    }

    /**
     * The full address of a link, for a text that leaves the app. It is the
     * web address people open, the same origin the files page builds its link
     * from; the app address is the fallback when no web address is set.
     */
    public function url(FileLink $link): string
    {
        $base = '' !== trim($this->frontendUrl) ? $this->frontendUrl : $this->appUrl;

        return rtrim(trim($base), '/').self::path($link);
    }
}
