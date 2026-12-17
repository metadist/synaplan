<?php

declare(strict_types=1);

namespace App\Service\PlatformLink;

use App\Entity\CloudWatch;

/**
 * Whether a linked cloud lets Synaplan read a folder, checked before the app
 * is asked. The app checks again on every pickup and has the last word.
 *
 * "All" reads everything and "only what I allow" the folders the app
 * reported. In both narrower modes a folder the person watches may be read
 * too: that folder itself, not the folders inside it, as the app's own check
 * does. A watch that was stopped, or whose folder is gone, no longer counts.
 */
final class PickupScope
{
    private function __construct()
    {
    }

    /**
     * @param array{mode: string, folders: list<array{id: string, path: string}>} $scope
     * @param array<string, mixed>                                                $selector
     * @param list<CloudWatch>                                                    $watches  of this identity
     */
    public static function allows(array $scope, array $selector, array $watches): bool
    {
        if ('all' === $scope['mode']) {
            return true;
        }
        $folderId = is_string($selector['folder_id'] ?? null) ? $selector['folder_id'] : '';
        $folderPath = is_string($selector['folder_path'] ?? null) ? $selector['folder_path'] : '';
        foreach ($scope['folders'] as $folder) {
            if (('' !== $folderId && $folder['id'] === $folderId) || ('' !== $folderPath && $folder['path'] === $folderPath)) {
                return true;
            }
        }
        $path = trim($folderPath, '/');
        foreach ($watches as $watch) {
            if (!self::opens($watch)) {
                continue;
            }
            if (('' !== $folderId && $watch->getTargetId() === $folderId) || ('' !== $path && trim($watch->getTargetPath(), '/') === $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The folders these watches let Synaplan read, by the path a read names.
     *
     * @param list<CloudWatch> $watches of one identity
     *
     * @return list<string>
     */
    public static function watchedFolders(array $watches): array
    {
        $paths = [];
        foreach ($watches as $watch) {
            $path = trim($watch->getTargetPath(), '/');
            if (self::opens($watch) && '' !== $path && !in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    private static function opens(CloudWatch $watch): bool
    {
        return CloudWatch::KIND_FOLDER === $watch->getTargetKind()
            && CloudWatch::STATE_STOPPED !== $watch->getState()
            && CloudWatch::REASON_TARGET_GONE !== $watch->getReason();
    }
}
