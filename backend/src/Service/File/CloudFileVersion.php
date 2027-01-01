<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\File;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;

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
    private const OWN = 'web_upload';

    /** Where a newer version can come from. The source of other files says what they belong to, a mail for instance. */
    private const REPLACED_FROM_ELSEWHERE = [...File::INCOMING_SOURCES, 'notion', 'api'];

    /**
     * Writes a new version into the row of the one before. The row is locked
     * and looked up first: a reader that ended a moment ago has marked it as
     * searchable, and a change is only written against what is stored now.
     *
     * @param callable(): void $write
     * @param callable(): bool $undo  takes away what was stored for the new version, when it could not be written
     *
     * @return bool false when the row stopped being a copy of this cloud file after it was looked up, because
     *              somebody changed it here ({@see self::detach()}): nothing is written, and nothing taken away
     */
    public static function replace(EntityManagerInterface $entityManager, File $file, callable $write, callable $undo): bool
    {
        $origin = [$file->getSource(), $file->getSourceId()];
        try {
            return self::locked($entityManager, $file, static function () use ($file, $origin, $write): bool {
                if ([$file->getSource(), $file->getSourceId()] !== $origin) {
                    return false;
                }
                $write();

                return true;
            });
        } catch (\Throwable $error) {
            $undo();

            throw $error;
        }
    }

    /**
     * Works on the row as it is stored now, and lets nobody else change it
     * until that is done.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function locked(EntityManagerInterface $entityManager, File $file, callable $work): mixed
    {
        $entityManager->beginTransaction();
        try {
            $entityManager->refresh($file, LockMode::PESSIMISTIC_WRITE);
            $result = $work();
            $entityManager->flush();
            $entityManager->commit();

            return $result;
        } catch (\Throwable $error) {
            $entityManager->rollback();

            throw $error;
        }
    }

    /** The next version from the cloud takes the place of the file. */
    public static function isFollowing(File $file): bool
    {
        return $file->isKeepSynced() && null === $file->getSourceDeletedAt();
    }

    /**
     * From now on the file is replaced by the next version from the cloud.
     *
     * @return bool false when it is no copy of that cloud file any more, because somebody changed or deleted it here
     */
    public static function follow(EntityManagerInterface $entityManager, File $file, string $sourceId): bool
    {
        try {
            return self::locked($entityManager, $file, static function () use ($file, $sourceId): bool {
                if ($file->getSourceId() !== $sourceId) {
                    return false;
                }
                $file->setKeepSynced(true);

                return true;
            });
        } catch (EntityNotFoundException) {
            return false;
        }
    }

    /**
     * A copy of a file from elsewhere is a file of its own once it was changed
     * here: no version from there counts as read with it, and none may come and
     * replace the changes. An upload finds its copy by the source, with the id
     * or only the name of the file, so all of these go.
     */
    public static function detach(File $file): void
    {
        if (\in_array($file->getSource(), self::REPLACED_FROM_ELSEWHERE, true)) {
            $file->setSource(self::OWN)->setSourceId(null)->setSourceInstance(null)->setSourceEtag(null)
                ->setSourceDeletedAt(null)->setKeepSynced(false)->setStale(false);
        }
    }

    /**
     * Marks a file that was read as searchable, unless it is stored elsewhere,
     * is a cloud file in another knowledge folder or has other contents by
     * now: its vectors were made for the one before. The row is locked, so an upload or
     * a save comes before this or after it, never in between.
     *
     * @param int              $chunks      how many entries the file has in the index
     * @param string           $path        where the file was stored when it was read
     * @param callable(): bool $isUnchanged whether its contents are still those that were read
     */
    public static function publish(EntityManagerInterface $entityManager, File $file, int $chunks, string $path, callable $isUnchanged): bool
    {
        [$isFromACloud, $folder] = [null !== $file->getSourceId(), $file->getGroupKey()];

        return self::locked($entityManager, $file, static function () use ($file, $chunks, $path, $isFromACloud, $folder, $isUnchanged): bool {
            if ($file->getFilePath() !== $path || ($isFromACloud && $file->getGroupKey() !== $folder) || !$isUnchanged()) {
                return false;
            }
            $file->markVectorized();
            $file->setChunkCount($chunks);

            return true;
        });
    }
}
