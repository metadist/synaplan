<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A newer version of a cloud file can take the place of the one that is being
 * read, by the worker of a watch or by the request of a person. The text of
 * the old one must then never pass for the new one, also when the reader ends
 * right afterwards.
 *
 * Every version is stored under a path of its own, so the path tells which
 * one a reader has read.
 */
final class CloudFileVersion
{
    /**
     * Writes a new version into the row of the one before. The row is locked
     * and looked up first: a reader that ended a moment ago has marked it as
     * searchable, and a change is only written against what is stored now.
     *
     * @param callable(): void $write
     * @param callable(): bool $undo  takes away what was stored for the new version, when it could not be written
     */
    public static function replace(EntityManagerInterface $entityManager, File $file, callable $write, callable $undo): void
    {
        $entityManager->beginTransaction();
        try {
            $entityManager->refresh($file, LockMode::PESSIMISTIC_WRITE);
            $write();
            $entityManager->flush();
            $entityManager->commit();
        } catch (\Throwable $error) {
            $entityManager->rollback();
            $undo();

            throw $error;
        }
    }

    /**
     * Marks a file that was read as searchable, unless it is stored elsewhere
     * or belongs to another knowledge folder by now: its vectors were made for
     * the one before. The row is locked, so an upload comes before this or
     * after it, never in between.
     *
     * @param int    $chunks how many entries the file has in the index
     * @param string $path   where the file was stored when it was read
     */
    public static function publish(EntityManagerInterface $entityManager, File $file, int $chunks, string $path): bool
    {
        if (null === $file->getSourceId()) {
            $file->markVectorized();
            $file->setChunkCount($chunks);
            $entityManager->flush();

            return true;
        }

        return $entityManager->wrapInTransaction(static function () use ($entityManager, $file, $chunks, $path): bool {
            $read = [$file->getGroupKey(), $path];
            $entityManager->refresh($file, LockMode::PESSIMISTIC_WRITE);
            if ([$file->getGroupKey(), $file->getFilePath()] !== $read) {
                return false;
            }
            $file->markVectorized();
            $file->setChunkCount($chunks);

            return true;
        });
    }
}
