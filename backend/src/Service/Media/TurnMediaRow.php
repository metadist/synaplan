<?php

declare(strict_types=1);

namespace App\Service\Media;

/**
 * The usage row a turn writes for the medium it made: which limit it counts
 * against, or none.
 *
 * A turn writes the row for a medium it made itself. A medium that a job in
 * the background makes is counted when the job ends
 * ({@see MediaJobUsageRecorder}), with its model and its cost. A row at the
 * end of the turn as well counted one file twice against the plan (#4139).
 * A job that fails leaves no row: nothing was made. Until a job ends it is
 * held against what the plan has left
 * ({@see \App\Service\Message\Handler\Media\MediaTurnBudget}).
 */
final class TurnMediaRow
{
    private const ACTIONS = ['image' => 'IMAGES', 'video' => 'VIDEOS', 'audio' => 'AUDIOS'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $metadata the metadata of the turn's answer
     */
    public static function action(array $metadata): ?string
    {
        if (!empty($metadata['media_job'])) {
            return null;
        }
        $type = $metadata['media_type'] ?? null;

        return \is_string($type) ? (self::ACTIONS[$type] ?? null) : null;
    }
}
