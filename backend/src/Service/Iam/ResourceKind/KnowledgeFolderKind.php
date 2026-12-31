<?php

declare(strict_types=1);

namespace App\Service\Iam\ResourceKind;

use App\Entity\Project;
use App\Repository\FileRepository;
use App\Service\File\KnowledgeFolderLabels;
use App\Service\Iam\Permission;

/**
 * Knowledge folder identity is (ownerId, groupKey) on BFILES.
 * Resource id format: "{ownerId}:{groupKey}". A card's name stays the key;
 * `meta.label` is what the owner's folder is called (null when a machine
 * key's owner is gone), so a recipient never reads `TASKPROMPT:…`.
 */
final readonly class KnowledgeFolderKind implements ShareableResourceKindInterface
{
    use DescribesResourcesIndividually;

    public const KEY = 'knowledge_folder';

    public function __construct(
        private FileRepository $fileRepository,
        private KnowledgeFolderLabels $folderLabels,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function ownerId(string $resourceId): ?int
    {
        $parsed = self::parseId($resourceId);
        if (null === $parsed) {
            return null;
        }

        [$ownerId, $groupKey] = $parsed;
        if (!$this->fileRepository->existsForUserAndGroupKey($ownerId, $groupKey)) {
            return null;
        }

        return $ownerId;
    }

    public function describe(string $resourceId): ResourceCard
    {
        $parsed = self::parseId($resourceId);
        if (null === $parsed) {
            return new ResourceCard($resourceId, $resourceId, 'folder');
        }

        [$ownerId, $groupKey] = $parsed;
        $counts = $this->fileRepository->getGroupCountsByUser($ownerId);
        $labels = $this->folderLabels->forOwner($ownerId, [$groupKey]);

        return new ResourceCard(
            $resourceId,
            $groupKey,
            'folder',
            ['fileCount' => $counts[$groupKey] ?? 0, 'ownerId' => $ownerId, 'label' => $labels[$groupKey] ?? null],
        );
    }

    public function listOwnedBy(int $userId): iterable
    {
        $counts = $this->fileRepository->getGroupCountsByUser($userId);
        $labels = $this->folderLabels->forOwner($userId, array_map('strval', array_keys($counts)));
        foreach ($counts as $groupKey => $count) {
            if (Project::isGroupKey((string) $groupKey)) {
                continue;
            }
            $id = self::resourceId($userId, (string) $groupKey);
            yield new ResourceCard($id, (string) $groupKey, 'folder', [
                'fileCount' => $count,
                'ownerId' => $userId,
                'label' => $labels[$groupKey] ?? null,
            ]);
        }
    }

    public function onShareChanged(string $resourceId, ?array $revokedSubject = null): void
    {
    }

    public function supportedPermissions(): array
    {
        return [Permission::Read, Permission::Use, Permission::Edit, Permission::Manage];
    }

    public function assertShareable(string $resourceId): void
    {
    }

    public static function resourceId(int $ownerId, string $groupKey): string
    {
        return $ownerId.':'.$groupKey;
    }

    /**
     * @return array{0: int, 1: string}|null null also for the folder of a project: that is shared as a project
     */
    public static function parseId(string $resourceId): ?array
    {
        $pos = strpos($resourceId, ':');
        if (false === $pos) {
            return null;
        }

        $ownerRaw = substr($resourceId, 0, $pos);
        $groupKey = substr($resourceId, $pos + 1);
        if ('' === $ownerRaw || '' === $groupKey || !ctype_digit($ownerRaw) || Project::isGroupKey($groupKey)) {
            return null;
        }

        return [(int) $ownerRaw, $groupKey];
    }
}
