<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A newer version of a cloud file can take the place of the one that is being
 * read. The text of the old one must then never pass for the new one, also
 * when the reader ends right afterwards.
 */
final class CloudFileVersion
{
    /**
     * Marks a file that was read as searchable, unless it holds another
     * version or belongs to another knowledge folder by now: its vectors were
     * made for the one before. The row is locked, so an upload comes before
     * this or after it, never in between.
     *
     * @param string|null $version the version that was read; null for a file that is no cloud file
     */
    public static function publish(EntityManagerInterface $entityManager, File $file, ?string $version): bool
    {
        if (null === $version) {
            $file->markVectorized();
            $entityManager->flush();

            return true;
        }

        return $entityManager->wrapInTransaction(static function () use ($entityManager, $file, $version): bool {
            $folder = $file->getGroupKey();
            $entityManager->refresh($file, LockMode::PESSIMISTIC_WRITE);
            if ($file->getSourceEtag() !== $version || $file->getGroupKey() !== $folder) {
                return false;
            }
            $file->markVectorized();

            return true;
        });
    }
}
