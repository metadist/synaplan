<?php

declare(strict_types=1);

namespace App\Service\Voice;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobService;

/**
 * Whether a picture, video or audio that a live conversation started is
 * ready. The voice sidecar asks while the render runs, so the voice can say
 * that it is done. Only a row that this session made is answered.
 */
final readonly class VoiceLiveArtifactState
{
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';

    public function __construct(
        private MessageRepository $messages,
        private MediaJobService $mediaJobs,
    ) {
    }

    /**
     * @return array{state: string, type: string}
     */
    public function of(int $sessionId, int $messageId): array
    {
        $message = $this->messages->find($messageId);
        if (!$message instanceof Message || $message->getMeta(VoiceLiveArtifact::META_SESSION) !== (string) $sessionId) {
            return ['state' => self::UNKNOWN, 'type' => ''];
        }

        $jobs = $this->mediaJobs->findByMessage($messageId);
        if ([] === $jobs) {
            return ['state' => self::UNKNOWN, 'type' => ''];
        }

        $type = 1 === count($jobs) ? $jobs[0]->getType() : 'results';
        $completed = false;
        foreach ($jobs as $job) {
            if (!$job->isTerminal()) {
                return ['state' => self::RUNNING, 'type' => $type];
            }
            $completed = $completed || MediaJob::STATUS_COMPLETED === $job->getStatus();
        }

        return ['state' => $completed ? self::COMPLETED : self::FAILED, 'type' => $type];
    }
}
