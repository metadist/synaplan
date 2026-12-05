<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Voice;

use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobService;
use App\Service\Voice\VoiceLiveArtifact;
use App\Service\Voice\VoiceLiveArtifactState;
use PHPUnit\Framework\TestCase;

/**
 * The voice says "your video is ready" only when Synaplan says so, and only
 * about a row the asking session made itself.
 */
final class VoiceLiveArtifactStateTest extends TestCase
{
    private const SESSION_ID = 77;
    private const MESSAGE_ID = 501;

    public function testARenderThatStillRunsIsRunning(): void
    {
        $state = $this->state($this->madeBy(self::SESSION_ID), [$this->job(MediaJob::TYPE_VIDEO, MediaJob::STATUS_RUNNING)]);

        self::assertSame(['state' => 'running', 'type' => 'video'], $state->of(self::SESSION_ID, self::MESSAGE_ID));
    }

    public function testAFinishedRenderIsCompleted(): void
    {
        $state = $this->state($this->madeBy(self::SESSION_ID), [$this->job(MediaJob::TYPE_IMAGE, MediaJob::STATUS_COMPLETED)]);

        self::assertSame(['state' => 'completed', 'type' => 'image'], $state->of(self::SESSION_ID, self::MESSAGE_ID));
    }

    public function testARenderThatFailedIsFailed(): void
    {
        $state = $this->state($this->madeBy(self::SESSION_ID), [$this->job(MediaJob::TYPE_VIDEO, MediaJob::STATUS_TIMED_OUT)]);

        self::assertSame(['state' => 'failed', 'type' => 'video'], $state->of(self::SESSION_ID, self::MESSAGE_ID));
    }

    public function testSeveralRendersAreDoneWhenTheLastOneIs(): void
    {
        $jobs = [
            $this->job(MediaJob::TYPE_IMAGE, MediaJob::STATUS_COMPLETED),
            $this->job(MediaJob::TYPE_VIDEO, MediaJob::STATUS_RUNNING),
        ];
        self::assertSame('running', $this->state($this->madeBy(self::SESSION_ID), $jobs)->of(self::SESSION_ID, self::MESSAGE_ID)['state']);

        $jobs[1]->setStatus(MediaJob::STATUS_FAILED);
        self::assertSame(
            ['state' => 'completed', 'type' => 'results'],
            $this->state($this->madeBy(self::SESSION_ID), $jobs)->of(self::SESSION_ID, self::MESSAGE_ID),
        );
    }

    public function testAnotherSessionsRowIsNotAnswered(): void
    {
        $state = $this->state($this->madeBy(78), [$this->job(MediaJob::TYPE_IMAGE, MediaJob::STATUS_COMPLETED)]);

        self::assertSame(['state' => 'unknown', 'type' => ''], $state->of(self::SESSION_ID, self::MESSAGE_ID));
    }

    public function testAMissingRowOrARowWithoutARenderIsUnknown(): void
    {
        self::assertSame('unknown', $this->state(null, [])->of(self::SESSION_ID, self::MESSAGE_ID)['state']);
        self::assertSame('unknown', $this->state($this->madeBy(self::SESSION_ID), [])->of(self::SESSION_ID, self::MESSAGE_ID)['state']);
    }

    /**
     * @param list<MediaJob> $jobs
     */
    private function state(?Message $message, array $jobs): VoiceLiveArtifactState
    {
        $messages = $this->createStub(MessageRepository::class);
        $messages->method('find')->willReturn($message);
        $mediaJobs = $this->createStub(MediaJobService::class);
        $mediaJobs->method('findByMessage')->willReturn($jobs);

        return new VoiceLiveArtifactState($messages, $mediaJobs);
    }

    private function madeBy(int $sessionId): Message
    {
        $message = (new Message())->setUserId(4)->setDirection('OUT')->setText('__VIDEO_GENERATED__');
        $message->setMeta(VoiceLiveArtifact::META_SESSION, (string) $sessionId);

        return $message;
    }

    private function job(string $type, string $status): MediaJob
    {
        return (new MediaJob())->setType($type)->setStatus($status);
    }
}
