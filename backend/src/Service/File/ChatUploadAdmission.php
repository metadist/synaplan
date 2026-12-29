<?php

declare(strict_types=1);

namespace App\Service\File;

use App\Entity\User;
use App\Repository\StagedChatFileQuery;
use App\Service\RateLimitService;
use App\Service\Usage\PlanLimitRoom;
use App\Service\Usage\TranscriptionUsageRecorder;

/**
 * The check before a file for a chat message is stored and read.
 *
 * The file is counted when its message is sent, so one that is never sent
 * uses up nothing. Until then it holds a place, or one message could carry
 * any number of files past the limit.
 */
final readonly class ChatUploadAdmission
{
    /**
     * A file that was attached and left behind gives its place back after this
     * time. Short, because a file of a closed tab cannot be removed by hand.
     */
    private const HELD_FOR_S = 900;

    public function __construct(
        private RateLimitService $rates,
        private StagedChatFileQuery $staged,
    ) {
    }

    /**
     * Dictation is speech to text, not the reading of a file: it has a limit
     * of its own and holds no place.
     *
     * @return array<string, mixed>|null the body of the 429, or null while the file may be read
     */
    public function refusal(User $user, bool $isDictation): ?array
    {
        $action = $isDictation ? TranscriptionUsageRecorder::ACTION : FileReadingLimit::ACTION;
        $check = $this->rates->checkLimit($user, $action);
        if (!$isDictation) {
            $check = PlanLimitRoom::hold($check, fn (): int => $this->staged->countNotCounted((int) $user->getId(), time() - self::HELD_FOR_S));
        }

        return ($check['allowed'] ?? false) ? null : FileReadingLimit::answer($action, $check);
    }
}
