<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Entity\File;
use App\Entity\Message;
use App\Repository\MessageRepository;
use App\Service\File\ThumbnailService;
use App\Service\Media\GeneratedFileRegistrar;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobMessageSync;
use App\Service\Media\MediaJobRealtimeNotifier;
use App\Service\Media\MediaJobService;
use App\Service\Media\MediaJobTerminalEvent;
use App\Service\Media\MediaJobUsageRecorder;
use App\Service\Multitask\TaskPlanStore;
use App\Service\Usage\RecordedUsage;
use App\Service\Usage\TurnUsageRows;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * #1251: the ASYNC (detached-job) media path must persist the spoken TTS script
 * as BFILETEXT, exactly like the synchronous MediaGenerationHandler path. Before
 * this, MediaJobMessageSync::attachGeneratedFile registered the audio File
 * without source text, so a later "what was said?" follow-up / knowledge-base
 * add fell through to Whisper/Tika and stored the MP3 duration instead.
 */
final class MediaJobMessageSyncTest extends TestCase
{
    private MessageRepository&MockObject $messageRepository;
    private MediaJobService&MockObject $mediaJobService;
    private GeneratedFileRegistrar&MockObject $fileRegistrar;
    private MediaJobRealtimeNotifier&MockObject $realtimeNotifier;
    private MediaJobUsageRecorder&MockObject $usageRecorder;
    private TaskPlanStore&MockObject $taskPlanStore;
    private ThumbnailService&MockObject $thumbnailService;
    private EntityManagerInterface&MockObject $em;
    private MediaJobMessageSync $sync;
    private ?Message $syncedMessage = null;

    protected function setUp(): void
    {
        $this->messageRepository = $this->createMock(MessageRepository::class);
        $this->mediaJobService = $this->createMock(MediaJobService::class);
        $this->fileRegistrar = $this->createMock(GeneratedFileRegistrar::class);
        $this->realtimeNotifier = $this->createMock(MediaJobRealtimeNotifier::class);
        $this->usageRecorder = $this->createMock(MediaJobUsageRecorder::class);
        $this->taskPlanStore = $this->createMock(TaskPlanStore::class);
        $this->thumbnailService = $this->createMock(ThumbnailService::class);
        $this->em = $this->createMock(EntityManagerInterface::class);

        $this->sync = new MediaJobMessageSync(
            $this->messageRepository,
            $this->mediaJobService,
            $this->fileRegistrar,
            $this->realtimeNotifier,
            $this->usageRecorder,
            $this->taskPlanStore,
            $this->thumbnailService,
            $this->em,
            new NullLogger(),
            new EventDispatcher(),
        );
    }

    /**
     * The turn writes no row for a file a job makes (#4139), so the job's row
     * is the only one. A chat deleted while the job ran must not lose it.
     */
    public function testAJobWhoseChatWasDeletedIsStillBilledForTheFileItMade(): void
    {
        $job = (new MediaJob('job-key-gone'))
            ->setUserId(7)
            ->setType(MediaJob::TYPE_IMAGE)
            ->setMessageId(55)
            ->setStatus(MediaJob::STATUS_COMPLETED)
            ->setResult(['file' => ['url' => '/api/v1/files/uploads/7/2026/12/picture.png', 'type' => 'image']]);
        $this->messageRepository->method('find')->willReturn(null);
        $this->usageRecorder->expects(self::once())->method('record')->with($job);
        $this->realtimeNotifier->expects(self::never())->method(self::anything());

        $this->sync->syncTerminalState($job);
    }

    public function testTheTerminalStateIsAnnouncedOnceTheAnswerIsUpdated(): void
    {
        $events = new EventDispatcher();
        $seen = [];
        $events->addListener(MediaJobTerminalEvent::class, static function (MediaJobTerminalEvent $event) use (&$seen): void {
            $seen[] = [$event->job->getJobKey(), $event->messageId];
        });
        $sync = new MediaJobMessageSync(
            $this->messageRepository,
            $this->mediaJobService,
            $this->fileRegistrar,
            $this->realtimeNotifier,
            $this->usageRecorder,
            $this->taskPlanStore,
            $this->thumbnailService,
            $this->em,
            new NullLogger(),
            $events,
        );

        $sync->syncTerminalState($this->completedJob(MediaJob::TYPE_IMAGE, 'a fox'));

        self::assertSame([['job-key-1', 55]], $seen);
    }

    public function testAFileOfAChatRunJoinsTheRunsAnswerAndLeavesItsTextAlone(): void
    {
        [$sync, $seen] = $this->runSync();
        $message = $this->runMessage(7, 3);
        $file = new File();
        $this->fileRegistrar->expects(self::once())->method('register')->willReturn($file);
        $this->realtimeNotifier->expects(self::never())->method('publishUpdate');

        $sync->syncTerminalState($this->runJob(MediaJob::STATUS_COMPLETED));

        self::assertSame('The run is still writing.', $message->getText());
        self::assertTrue($message->getFiles()->contains($file));
        self::assertSame([['run-job', 91]], $seen->events);
    }

    public function testAFinishedRunJobShowsWhatItCostUnderTheRunsAnswer(): void
    {
        [$sync] = $this->runSync();
        $message = $this->runMessage(7, 3);
        $message->setMeta('ai_usage_extra', (string) json_encode([['kind' => 'SORT', 'cost' => '0.002000', 'totalTokens' => 10]]));
        $this->fileRegistrar->method('register')->willReturn(new File());
        // Billing happens once; the second sync finds the row and adds none.
        $this->usageRecorder->method('record')->willReturnOnConsecutiveCalls(new RecordedUsage('0.040000', '0.040000', 0, 0, 0), new RecordedUsage('0.040000', '0.040000', 0, 0, 0));

        $sync->syncTerminalState($this->runJob(MediaJob::STATUS_COMPLETED));
        $sync->syncTerminalState($this->runJob(MediaJob::STATUS_COMPLETED));

        $rows = TurnUsageRows::all($message);
        self::assertSame(['SORT', 'IMAGE'], array_column($rows, 'kind'), 'A second sync adds no second row.');
        self::assertSame('0.040000', $rows[1]['cost']);
        self::assertSame('run-job', $rows[1]['jobId']);
    }

    public function testARunJobOfAnotherAccountShowsNoCostOnTheirAnswer(): void
    {
        [$sync] = $this->runSync();
        $message = $this->runMessage(8, 3);
        $this->usageRecorder->method('record')->willReturn(new RecordedUsage('0.040000', '0.040000', 0, 0, 0));

        $sync->syncTerminalState($this->runJob(MediaJob::STATUS_COMPLETED));

        self::assertSame([], TurnUsageRows::all($message));
    }

    public function testARunJobNeverTouchesAMessageOfAnotherAccount(): void
    {
        [$sync, $seen] = $this->runSync();
        $message = $this->runMessage(8, 3);
        $this->fileRegistrar->expects(self::never())->method('register');
        $this->usageRecorder->expects(self::once())->method('record');

        $sync->syncTerminalState($this->runJob(MediaJob::STATUS_COMPLETED));

        self::assertCount(0, $message->getFiles());
        self::assertSame([['run-job', 0]], $seen->events, 'The run is still woken, so it learns the file is missing.');
    }

    public function testAFailedRunJobAddsNoFileAndStillWakesTheRun(): void
    {
        [$sync, $seen] = $this->runSync();
        $this->runMessage(7, 3);
        $this->fileRegistrar->expects(self::never())->method('register');

        $sync->syncTerminalState($this->runJob(MediaJob::STATUS_FAILED));

        self::assertSame([['run-job', 91]], $seen->events);
    }

    /** @return array{MediaJobMessageSync, \stdClass} */
    private function runSync(): array
    {
        $seen = new \stdClass();
        $seen->events = [];
        $events = new EventDispatcher();
        $events->addListener(MediaJobTerminalEvent::class, static function (MediaJobTerminalEvent $event) use ($seen): void {
            $seen->events[] = [$event->job->getJobKey(), $event->messageId];
        });

        return [new MediaJobMessageSync(
            $this->messageRepository,
            $this->mediaJobService,
            $this->fileRegistrar,
            $this->realtimeNotifier,
            $this->usageRecorder,
            $this->taskPlanStore,
            $this->thumbnailService,
            $this->em,
            new NullLogger(),
            $events,
        ), $seen];
    }

    private function runMessage(int $userId, int $chatId): Message
    {
        $message = new Message();
        $message->setDirection('OUT');
        $message->setUserId($userId);
        $message->setChatId($chatId);
        $message->setText('The run is still writing.');
        (new \ReflectionProperty(Message::class, 'id'))->setValue($message, 91);
        $this->messageRepository->method('find')->willReturnCallback(static fn (int $id): ?Message => 91 === $id ? $message : null);

        return $message;
    }

    private function runJob(string $status): MediaJob
    {
        return (new MediaJob('run-job'))
            ->setUserId(7)
            ->setChatId(3)
            ->setType(MediaJob::TYPE_IMAGE)
            ->setMessageId(90)
            ->setPrompt('a fox')
            ->setStatus($status)
            ->setOptions([MediaJob::OPT_CHAT_RUN => ['run' => 'run-1', 'message' => 91]])
            ->setResult(['file' => ['url' => '/api/v1/files/uploads/7/2026/12/fox.png', 'type' => 'image']]);
    }

    public function testCompletedAudioJobPersistsSpokenScriptAsFileText(): void
    {
        $captured = [];
        $this->fileRegistrar->expects(self::once())
            ->method('register')
            ->willReturnCallback($this->captureRegisterArgs($captured));

        $this->sync->syncTerminalState($this->completedJob(
            MediaJob::TYPE_AUDIO,
            'Hello from Synaplan, this is a TTS routing test.',
        ));

        self::assertSame('Hello from Synaplan, this is a TTS routing test.', $captured['fileText']);
        self::assertSame('7/2026/07/voice.mp3', $captured['relativePath']);
        self::assertSame('audio', $captured['type']);
    }

    public function testCompletedImageJobDoesNotPassFileText(): void
    {
        $captured = [];
        $this->fileRegistrar->expects(self::once())
            ->method('register')
            ->willReturnCallback($this->captureRegisterArgs($captured));

        $this->sync->syncTerminalState($this->completedJob(
            MediaJob::TYPE_IMAGE,
            'a red balloon over a city',
        ));

        // A generated image prompt is a description, not spoken content — the
        // sync path never stored it as BFILETEXT, so neither must this one.
        self::assertNull($captured['fileText']);
    }

    /**
     * Pictures, films and speech that a media job makes reach Files here.
     * Without the provider and the model, Files read "Made by AI generated"
     * and the AI mark signed with the word "model".
     */
    public function testAJobsFileNamesTheProviderAndTheModelThatMadeIt(): void
    {
        $captured = [];
        $this->fileRegistrar->expects(self::once())
            ->method('register')
            ->willReturnCallback($this->captureRegisterArgs($captured));

        $job = $this->completedJob(MediaJob::TYPE_IMAGE, 'a fox')->setProvider('openai')->setModel('gpt-image-1');
        $this->sync->syncTerminalState($job);

        self::assertSame('openai', $captured['provider']);
        self::assertSame('openai gpt-image-1', $captured['model']);
    }

    public function testWhatTheWorkerRanWinsOverWhatTheJobAskedFor(): void
    {
        $captured = [];
        $this->fileRegistrar->method('register')->willReturnCallback($this->captureRegisterArgs($captured));

        // A detached job of a retired model asks for no provider; the worker
        // renders with the default and reports what ran.
        $job = $this->completedJob(MediaJob::TYPE_IMAGE, 'a fox')->setProvider('')->setModel('dall-e-2');
        $job->setResult(['file' => ['url' => '/api/v1/files/uploads/7/2026/07/fox.png', 'type' => 'image'], 'provider' => 'openai', 'model' => 'gpt-image-1']);
        $this->sync->syncTerminalState($job);

        self::assertSame('openai', $captured['provider']);
        self::assertSame('openai gpt-image-1', $captured['model']);
    }

    public function testAnIncognitoRunsFileNamesTheModelAndStaysEphemeral(): void
    {
        $captured = [];
        $this->fileRegistrar->expects(self::once())->method('register')->willReturnCallback($this->captureRegisterArgs($captured));

        $job = $this->runJob(MediaJob::STATUS_COMPLETED)
            ->setOptions([MediaJob::OPT_CHAT_RUN => ['run' => 'run-1', 'message' => 0, 'incognito' => true]])
            ->setProvider('openai')
            ->setModel('gpt-image-1');
        $this->sync->syncTerminalState($job);

        self::assertTrue($captured['ephemeral']);
        self::assertNull($captured['messageId']);
        self::assertSame('openai', $captured['provider']);
        self::assertSame('openai gpt-image-1', $captured['model']);
    }

    public function testAJobThatNeverLearnedItsProviderNamesNone(): void
    {
        $captured = [];
        $this->fileRegistrar->method('register')->willReturnCallback($this->captureRegisterArgs($captured));

        $this->sync->syncTerminalState($this->completedJob(MediaJob::TYPE_IMAGE, 'a fox'));

        self::assertNull($captured['provider'], 'the job default "unknown" is no provider');
        self::assertNull($captured['model']);
    }

    public function testCompletedImageJobPersistsTheStorageMarkerAndPrompt(): void
    {
        $this->fileRegistrar->method('register')->willReturn(new File());

        $this->sync->syncTerminalState($this->completedJob(MediaJob::TYPE_IMAGE, 'a fox'));

        self::assertInstanceOf(Message::class, $this->syncedMessage);
        self::assertSame('__IMAGE_GENERATED__', $this->syncedMessage->getText());
        self::assertSame('a fox', $this->syncedMessage->getMeta('media_prompt'));
    }

    public function testACompletedJobKeepsTheNoteThatTheFileWasNotSaved(): void
    {
        $this->fileRegistrar->method('register')->willReturn(new File());
        $job = $this->completedJob(MediaJob::TYPE_IMAGE, 'a fox');
        $job->setOptions([MediaJob::OPT_FOLDER_NOTE => 'The image was not saved: no Nextcloud folder is connected.']);

        $this->sync->syncTerminalState($job);

        self::assertSame("__IMAGE_GENERATED__\n\nThe image was not saved: no Nextcloud folder is connected.", $this->syncedMessage?->getText());
    }

    public function testACancelledJobDropsTheNoteAboutSaving(): void
    {
        $job = $this->terminalJob(MediaJob::TYPE_IMAGE, MediaJob::STATUS_CANCELLED, 'a fox');
        $job->setOptions([MediaJob::OPT_FOLDER_NOTE => 'The image was not saved: no Nextcloud folder is connected.']);
        $this->syncedMessage->setText('The image was not saved: no Nextcloud folder is connected.');

        $this->sync->syncTerminalState($job);

        self::assertSame('__IMAGE_GENERATING__', $this->syncedMessage->getText());
    }

    public function testMultitaskPlaceholderReplyIsReplacedWithTheStorageMarker(): void
    {
        $this->fileRegistrar->method('register')->willReturn(new File());
        $job = $this->completedJob(MediaJob::TYPE_IMAGE, 'a fox', '/api/v1/files/uploads/7/2026/07/fox.png');
        $job->setNodeId('n1');
        $this->syncedMessage->setText("I couldn't fully complete that request.");

        $this->sync->syncTerminalState($job);

        self::assertSame('__IMAGE_GENERATED__', $this->syncedMessage->getText());
        self::assertSame('a fox', $this->syncedMessage->getMeta('media_prompt'));
    }

    public function testMultitaskAssembledProseIsNotReplaced(): void
    {
        $this->fileRegistrar->method('register')->willReturn(new File());
        $job = $this->completedJob(MediaJob::TYPE_IMAGE, 'a fox', '/api/v1/files/uploads/7/2026/07/fox.png');
        $job->setNodeId('n1');
        $this->syncedMessage->setText('Here is your parrot.');

        $this->sync->syncTerminalState($job);

        self::assertSame('Here is your parrot.', $this->syncedMessage->getText());
        self::assertNull($this->syncedMessage->getMeta('media_prompt'));
    }

    public function testMultitaskFailedJobClearsAGeneratingPlaceholder(): void
    {
        $job = $this->terminalJob(MediaJob::TYPE_IMAGE, MediaJob::STATUS_FAILED, 'a fox');
        $job->setNodeId('n1');
        $this->syncedMessage->setText('__IMAGE_GENERATING__');

        $this->sync->syncTerminalState($job);

        self::assertSame('', $this->syncedMessage->getText());
    }

    public function testCompletedAudioJobWithBlankPromptPassesNullFileText(): void
    {
        $captured = [];
        $this->fileRegistrar->expects(self::once())
            ->method('register')
            ->willReturnCallback($this->captureRegisterArgs($captured));

        $this->sync->syncTerminalState($this->completedJob(MediaJob::TYPE_AUDIO, '   '));

        self::assertNull($captured['fileText']);
    }

    /**
     * #1499: async-generated videos are the common case for video; without a
     * poster generated + persisted here, BTHUMBPATH stays null forever and the
     * Generated grid never shows a video frame. Mirror the inline path.
     */
    public function testCompletedVideoJobGeneratesAndPersistsPoster(): void
    {
        $registered = new File();
        $this->fileRegistrar->method('register')->willReturn($registered);

        $this->thumbnailService->expects(self::once())
            ->method('generateThumbnail')
            ->with('7/2026/07/clip.mp4')
            ->willReturn('7/2026/07/clip_thumb.jpg');

        $this->sync->syncTerminalState($this->completedJob(
            MediaJob::TYPE_VIDEO,
            'a timelapse of a city at night',
            '/api/v1/files/uploads/7/2026/07/clip.mp4',
        ));

        self::assertSame('7/2026/07/clip_thumb.jpg', $registered->getThumbPath());
    }

    /**
     * Non-video jobs must never trigger ffmpeg poster extraction.
     */
    public function testCompletedAudioJobDoesNotGeneratePoster(): void
    {
        $this->fileRegistrar->method('register')->willReturn(new File());
        $this->thumbnailService->expects(self::never())->method('generateThumbnail');

        $this->sync->syncTerminalState($this->completedJob(
            MediaJob::TYPE_AUDIO,
            'Hello from Synaplan.',
        ));
    }

    /**
     * @param array<string, mixed> $captured
     */
    private function captureRegisterArgs(array &$captured): callable
    {
        return function (
            int $userId,
            ?string $relativePath,
            string $type,
            ?int $messageId = null,
            ?string $provider = null,
            bool $ephemeral = false,
            ?string $fileText = null,
            ?string $model = null,
        ) use (&$captured): File {
            $captured = compact('userId', 'relativePath', 'type', 'messageId', 'provider', 'ephemeral', 'fileText', 'model');

            return new File();
        };
    }

    private function completedJob(
        string $type,
        string $prompt,
        string $url = '/api/v1/files/uploads/7/2026/07/voice.mp3',
    ): MediaJob {
        return $this->terminalJob($type, MediaJob::STATUS_COMPLETED, $prompt, $url);
    }

    private function terminalJob(
        string $type,
        string $status,
        string $prompt,
        string $url = '/api/v1/files/uploads/7/2026/07/voice.mp3',
    ): MediaJob {
        $job = (new MediaJob('job-key-1'))
            ->setUserId(7)
            ->setType($type)
            ->setMessageId(55)
            ->setPrompt($prompt)
            ->setStatus($status)
            ->setResult([
                'file' => ['url' => $url, 'type' => $type],
            ]);

        $message = new Message();
        $message->setDirection('OUT');
        // Message::getId() has no setter — assign the persisted id via reflection
        // so setMeta() (which stamps MessageMeta::$messageId) works.
        $idProp = new \ReflectionProperty(Message::class, 'id');
        $idProp->setValue($message, 55);

        $this->syncedMessage = $message;
        $this->messageRepository->method('find')->willReturn($message);
        $this->mediaJobService->method('toStatusArray')->willReturn([
            'state' => MediaJob::STATUS_COMPLETED === $status ? 'completed' : 'failed',
        ]);
        $this->usageRecorder->method('record')->willReturn(null);

        return $job;
    }
}
