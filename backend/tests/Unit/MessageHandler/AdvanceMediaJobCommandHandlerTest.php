<?php

declare(strict_types=1);

namespace App\Tests\Unit\MessageHandler;

use App\AI\Exception\ProviderException;
use App\AI\Interface\SupportsAsyncVideo;
use App\AI\Service\AiFacade;
use App\Message\AdvanceMediaJobCommand;
use App\MessageHandler\AdvanceMediaJobCommandHandler;
use App\Service\File\UserUploadPathBuilder;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobConfig;
use App\Service\Media\MediaJobDispatcher;
use App\Service\Media\MediaJobMessageSync;
use App\Service\Media\MediaJobService;
use App\Service\Media\SyncMediaJobGenerator;
use App\Service\Message\Handler\MediaErrorMessageBuilder;
use PHPUnit\Framework\Constraint\IsType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\NativeType;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Sprint A acceptance for the async media-job advancer: each invocation does
 * EXACTLY ONE non-blocking step (no sleep, one provider call per call), the
 * state machine reaches a terminal state, the deadline is enforced, and every
 * failure becomes a localized, non-leaky message instead of an escaping throw.
 */
final class AdvanceMediaJobCommandHandlerTest extends TestCase
{
    private MediaJobService&MockObject $jobService;
    private MediaJobDispatcher&MockObject $dispatcher;
    private MediaJobConfig&MockObject $config;
    private MediaJobMessageSync&MockObject $messageSync;
    private AiFacade&MockObject $aiFacade;
    private SyncMediaJobGenerator&MockObject $syncGenerator;
    private LockFactory&MockObject $lockFactory;
    private SharedLockInterface&MockObject $lock;
    private string $uploadDir;
    private AdvanceMediaJobCommandHandler $handler;

    protected function setUp(): void
    {
        $this->jobService = $this->createMock(MediaJobService::class);
        $this->dispatcher = $this->createMock(MediaJobDispatcher::class);
        $this->config = $this->createMock(MediaJobConfig::class);
        $this->messageSync = $this->createMock(MediaJobMessageSync::class);
        $this->aiFacade = $this->createMock(AiFacade::class);
        $this->syncGenerator = $this->createMock(SyncMediaJobGenerator::class);
        $this->lockFactory = $this->createMock(LockFactory::class);
        $this->lock = $this->createMock(SharedLockInterface::class);

        $this->config->method('pollIntervalSeconds')->willReturn(3);
        $this->jobService->method('langFromJob')->willReturn('en');

        // By default the advance lock is granted; individual tests override.
        $this->lock->method('acquire')->willReturn(true);
        $this->lockFactory->method('createLock')->willReturn($this->lock);

        $this->uploadDir = sys_get_temp_dir().'/synaplan_media_test_'.uniqid('', true);

        $this->handler = new AdvanceMediaJobCommandHandler(
            $this->jobService,
            $this->dispatcher,
            $this->config,
            $this->messageSync,
            $this->aiFacade,
            new MediaErrorMessageBuilder(),
            new UserUploadPathBuilder(),
            $this->syncGenerator,
            $this->lockFactory,
            new NullLogger(),
            $this->uploadDir,
        );
    }

    protected function tearDown(): void
    {
        if (is_dir($this->uploadDir)) {
            $this->removeDir($this->uploadDir);
        }
    }

    public function testQueuedJobSubmitsThenMarksRunningAndReDispatchesAfterPollInterval(): void
    {
        $job = $this->job(MediaJob::STATUS_QUEUED);
        $job->setPrompt('a cat surfing');
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->expects(self::once())
            ->method('startVideoGeneration')
            ->with('a cat surfing', 7, self::callback(static fn (array $o): bool => 'higgsfield' === ($o['provider'] ?? null)))
            ->willReturn(['operationName' => 'op-1', 'provider' => 'higgsfield', 'model' => 'dop', 'duration' => 5, 'resolution' => '1080p']);

        $this->jobService->expects(self::once())->method('markSubmitting')->with($job);
        $this->jobService->expects(self::once())->method('markRunning')->with($job, 'op-1');
        $this->dispatcher->expects(self::once())->method('dispatch')->with($job, 3)->willReturn(true);

        // No polling/downloading on the submit step.
        $this->aiFacade->expects(self::never())->method('pollVideoOperation');
        $this->aiFacade->expects(self::never())->method('downloadVideoRaw');
        $this->jobService->expects(self::never())->method('markFailed');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));
    }

    public function testRunningJobStillRenderingUpdatesProgressAndReDispatches(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1');
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->expects(self::once())
            ->method('pollVideoOperation')
            ->with('op-1', 'higgsfield', 7, new IsType(NativeType::Array))
            ->willReturn(['done' => false, 'videoUri' => null, 'error' => null, 'status' => 'in_progress', 'percent' => 42]);

        $this->jobService->expects(self::once())->method('updateProgress')->with($job, 42, 'in_progress');
        $this->dispatcher->expects(self::once())->method('dispatch')->with($job, 3)->willReturn(true);

        $this->jobService->expects(self::never())->method('markFinalizing');
        $this->jobService->expects(self::never())->method('markCompleted');
        $this->jobService->expects(self::never())->method('markFailed');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));
    }

    public function testRunningJobDoneMovesToFinalizingImmediately(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1');
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->expects(self::once())
            ->method('pollVideoOperation')
            ->willReturn(['done' => true, 'videoUri' => 'https://cdn/out.mp4', 'error' => null, 'status' => 'completed', 'percent' => 100]);

        $this->jobService->expects(self::once())->method('updateProgress');
        $this->jobService->expects(self::once())->method('markFinalizing')->with($job);
        // Finalize is scheduled with no delay (delay = 0).
        $this->dispatcher->expects(self::once())->method('dispatch')->with($job, 0)->willReturn(true);

        $this->aiFacade->expects(self::never())->method('downloadVideoRaw');
        $this->jobService->expects(self::never())->method('markFailed');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertSame('https://cdn/out.mp4', $job->getOptions()['_outputUri'] ?? null, 'output handle must be stashed for the finalize step');
    }

    public function testAProviderCanNameItsDeadlineAndTheNextPoll(): void
    {
        $queued = $this->job(MediaJob::STATUS_QUEUED);
        $running = $this->job(MediaJob::STATUS_RUNNING)->setProviderRef('op-1');
        $this->jobService->method('findByKey')->willReturnMap([[$queued->getJobKey(), $queued], [$running->getJobKey(), $running]]);

        $this->aiFacade->method('startVideoGeneration')
            ->willReturn(['operationName' => 'op-1', 'provider' => 'loopling', 'model' => 'happywan', 'duration' => 5, 'resolution' => '720p', 'deadline_at' => 5000, 'poll_after_seconds' => 13]);
        // Fewer seconds than the platform's own interval change nothing.
        $this->aiFacade->method('pollVideoOperation')
            ->willReturn(['done' => false, 'videoUri' => null, 'error' => null, 'status' => 'running', 'percent' => 42, 'deadline_at' => 6000, 'poll_after_seconds' => 1]);

        $deadlines = [];
        $this->jobService->method('extendDeadline')->willReturnCallback(static function (MediaJob $job, ?int $at) use (&$deadlines): void {
            $deadlines[] = $at;
        });
        $delays = [];
        $this->dispatcher->method('dispatch')->willReturnCallback(static function (MediaJob $job, int $delay) use (&$delays): bool {
            $delays[] = $delay;

            return true;
        });

        $this->handler->__invoke(new AdvanceMediaJobCommand($queued->getJobKey()));
        $this->handler->__invoke(new AdvanceMediaJobCommand($running->getJobKey()));

        self::assertSame([5000, 6000], $deadlines);
        self::assertSame([13, 3], $delays);
    }

    public function testASubmitCarriesTheKeyOfItsJob(): void
    {
        $job = $this->job(MediaJob::STATUS_SUBMITTING);
        $this->jobService->method('findByKey')->willReturn($job);
        $this->dispatcher->method('dispatch')->willReturn(true);

        // A worker died after the submit: the second one asks under the same key.
        $this->aiFacade->expects(self::once())
            ->method('startVideoGeneration')
            ->with(self::anything(), 7, self::callback(static fn (array $o): bool => $job->getJobKey() === ($o[SupportsAsyncVideo::OPT_JOB_KEY] ?? null)))
            ->willReturn(['operationName' => 'op-1', 'provider' => 'loopling', 'model' => 'happywan', 'duration' => 5, 'resolution' => '720p']);

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));
    }

    public function testTheAmountTheProviderChargedReachesTheUsageOfTheJob(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1')->setOptions(['media_usage' => ['duration_seconds' => 5]]);
        $this->jobService->method('findByKey')->willReturn($job);
        $this->dispatcher->method('dispatch')->willReturn(true);
        $this->aiFacade->method('pollVideoOperation')
            ->willReturn(['done' => true, 'videoUri' => 'https://cdn/out.mp4', 'error' => null, 'status' => 'succeeded', 'percent' => 100, 'provider_cost' => 0.385]);

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertSame(['duration_seconds' => 5, 'provider_cost' => 0.385], $job->getOptions()['media_usage'] ?? null);
    }

    public function testFinalizingDownloadsSavesAndMarksCompleted(): void
    {
        $job = $this->job(MediaJob::STATUS_FINALIZING);
        $job->setOptions(['_outputUri' => 'https://cdn/out.mp4']);
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->expects(self::once())
            ->method('downloadVideoRaw')
            ->with('https://cdn/out.mp4', 'higgsfield', 7, new IsType(NativeType::Array))
            ->willReturn('RAW-MP4-BYTES');

        $captured = null;
        $this->jobService->expects(self::once())
            ->method('markCompleted')
            ->willReturnCallback(function (MediaJob $j, array $result) use (&$captured): bool {
                $captured = $result;

                return true;
            });

        $this->dispatcher->expects(self::never())->method('dispatch');
        $this->jobService->expects(self::never())->method('markFailed');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertIsArray($captured);
        self::assertIsArray($captured['file']);
        self::assertSame('video', $captured['file']['type']);
        self::assertSame('video/mp4', $captured['file']['mimeType']);
        self::assertStringStartsWith('/api/v1/files/uploads/', (string) $captured['file']['url']);

        // The bytes really landed on disk under the user's upload tree.
        $relative = substr((string) $captured['file']['url'], strlen('/api/v1/files/uploads/'));
        self::assertFileExists($this->uploadDir.'/'.$relative);
        self::assertSame('RAW-MP4-BYTES', file_get_contents($this->uploadDir.'/'.$relative));
    }

    public function testTheClipIsLetGoBeforeTheFinishedJobRegistersItsFile(): void
    {
        $clipBytes = 16 * 1024 * 1024;
        $job = $this->job(MediaJob::STATUS_FINALIZING);
        $job->setOptions(['_outputUri' => 'https://cdn/out.mp4']);
        $this->jobService->method('findByKey')->willReturn($job);
        // A new string for every call, so that nothing but the handler holds the clip.
        $this->aiFacade->method('downloadVideoRaw')->willReturnCallback(static fn (): string => str_repeat('a', $clipBytes));
        $this->jobService->method('markCompleted')->willReturn(true);

        // The sync registers the file, and marking it reads it again. With
        // the download still in memory, a clip at the size limit would be
        // there twice.
        $held = null;
        $before = memory_get_usage();
        $this->messageSync->expects(self::once())
            ->method('syncTerminalState')
            ->willReturnCallback(static function () use (&$held, $before): void {
                $held = memory_get_usage() - $before;
            });

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertLessThan(intdiv($clipBytes, 2), $held, 'The clip is still in memory while its file is registered.');
    }

    public function testPollErrorRetriesTransientlyThenFailsWithLocalizedNonLeakyMessage(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1');
        // Already at the last allowed transient attempt, so the next provider
        // error trips the cap and surfaces a localized failure.
        $job->setOptions(['_transientFailures' => 5]);
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->method('pollVideoOperation')
            ->willReturn(['done' => false, 'videoUri' => null, 'error' => 'invalid_image_url: could not fetch']);

        $captured = null;
        $this->jobService->expects(self::once())
            ->method('markFailed')
            ->willReturnCallback(function (MediaJob $j, string $message) use (&$captured): bool {
                $captured = $message;

                return true;
            });

        // At the cap, we fail rather than re-dispatch.
        $this->dispatcher->expects(self::never())->method('dispatch');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertIsString($captured);
        self::assertStringContainsStringIgnoringCase('image', $captured);
        // The raw provider token must never leak to the user-facing message.
        self::assertStringNotContainsString('invalid_image_url', $captured);
    }

    public function testContentBlockedPollFailureFailsImmediatelyWithoutTransientRetry(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1');
        $this->jobService->method('findByKey')->willReturn($job);

        // A definitive content/safety block from the provider — the operation is
        // finished and the identical prompt can never succeed.
        $this->aiFacade->method('pollVideoOperation')
            ->willThrowException(ProviderException::contentBlocked('google', 'SAFETY', 'real people likeness'));

        $captured = null;
        $this->jobService->expects(self::once())
            ->method('markFailed')
            ->willReturnCallback(function (MediaJob $j, string $message) use (&$captured): bool {
                $captured = $message;

                return true;
            });

        // It must NOT be treated as transient: no heartbeat-retry, no re-dispatch.
        $this->jobService->expects(self::never())->method('heartbeat');
        $this->dispatcher->expects(self::never())->method('dispatch');
        $this->messageSync->expects(self::once())->method('syncTerminalState')->with($job);

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertIsString($captured);
        // The user-facing copy explains the safety block (not a generic "try again").
        self::assertStringContainsStringIgnoringCase('SAFETY', $captured);
    }

    public function testFailureKeepsTheSentenceCleanAndStashesDiagnostics(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1');
        $job->setUserId(1);
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->method('pollVideoOperation')
            ->willThrowException(ProviderException::contentBlocked('google', 'SAFETY', 'real people likeness'));

        $captured = null;
        $this->jobService->expects(self::once())
            ->method('markFailed')
            ->willReturnCallback(function (MediaJob $j, string $message) use (&$captured): bool {
                $captured = $message;

                return true;
            });

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertIsString($captured);
        self::assertStringNotContainsString('Provider: google', $captured);
        self::assertStringNotContainsString('Admin diagnostics', $captured);
        self::assertSame('content_filtered', $job->getOptions()[MediaJob::OPT_ERROR_REASON]);
        $debug = $job->getOptions()[MediaJob::OPT_ERROR_DEBUG];
        self::assertIsString($debug);
        self::assertStringContainsString('Provider: google', $debug);
    }

    public function testTransientPollFailureReDispatchesWithBackoffInsteadOfFailing(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1');
        $this->jobService->method('findByKey')->willReturn($job);

        // A network/transport blip — NOT a definitive failure.
        $this->aiFacade->method('pollVideoOperation')
            ->willThrowException(new \RuntimeException('Connection timed out'));

        // The render must keep going: heartbeat + re-dispatch, never markFailed.
        $this->jobService->expects(self::atLeastOnce())->method('heartbeat')->with($job);
        $this->jobService->expects(self::never())->method('markFailed');
        $this->dispatcher->expects(self::once())
            ->method('dispatch')
            ->with($job, self::greaterThan(0))
            ->willReturn(true);

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertSame(1, $job->getOptions()['_transientFailures'] ?? null);
    }

    public function testSyncImageJobGeneratesAndCompletesInOneStep(): void
    {
        $job = $this->job(MediaJob::STATUS_QUEUED);
        $job->setType(MediaJob::TYPE_IMAGE)->setPrompt('a red balloon')->setDeadlineAt(time() + 240);
        $this->jobService->method('findByKey')->willReturn($job);
        $this->lock->expects(self::once())
            ->method('refresh')
            ->with(self::greaterThanOrEqual(240.0));

        $result = [
            'file' => ['url' => '/api/v1/files/uploads/x.png', 'type' => 'image', 'mimeType' => 'image/png'],
            'provider' => 'openai',
            'model' => 'gpt-image-1',
        ];
        $this->syncGenerator->expects(self::once())->method('generate')->with($job)->willReturn($result);

        $this->jobService->expects(self::once())->method('markSubmitting')->with($job);
        $this->jobService->expects(self::once())->method('markCompleted')->with($job, $result)->willReturn(true);
        $this->messageSync->expects(self::once())->method('syncTerminalState')->with($job);

        // Image jobs never touch the video async API and never poll.
        $this->aiFacade->expects(self::never())->method('startVideoGeneration');
        $this->aiFacade->expects(self::never())->method('pollVideoOperation');
        $this->dispatcher->expects(self::never())->method('dispatch');
        $this->jobService->expects(self::never())->method('markFailed');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));
    }

    public function testSyncImageJobFailureIsLocalizedAndNonLeaky(): void
    {
        $job = $this->job(MediaJob::STATUS_QUEUED);
        $job->setType(MediaJob::TYPE_IMAGE)->setPrompt('a red balloon');
        $this->jobService->method('findByKey')->willReturn($job);

        $this->syncGenerator->method('generate')
            ->willThrowException(new \RuntimeException('provider 500: upstream_xyz'));

        $captured = null;
        $this->jobService->expects(self::once())
            ->method('markFailed')
            ->willReturnCallback(function (MediaJob $j, string $message) use (&$captured): bool {
                $captured = $message;

                return true;
            });

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertIsString($captured);
        self::assertStringNotContainsString('upstream_xyz', $captured);
    }

    public function testSyncImageJobTextOnlyReplyStoresTheLocalizedQuote(): void
    {
        $job = $this->job(MediaJob::STATUS_QUEUED);
        $job->setType(MediaJob::TYPE_IMAGE)
            ->setProvider('google')
            ->setModel('gemini-3.1-flash-image')
            ->setPrompt('Wie viele Fenster hat dieses Haus?')
            ->setOptions(['lang' => 'de']);
        $this->jobService->method('findByKey')->willReturn($job);

        $this->syncGenerator->method('generate')
            ->willThrowException(ProviderException::noImage('google', 'gemini-3.1-flash-image', '10', 'STOP'));

        $captured = null;
        $this->jobService->expects(self::once())
            ->method('markFailed')
            ->willReturnCallback(function (MediaJob $j, string $message) use (&$captured): bool {
                $captured = $message;

                return true;
            });

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));

        self::assertSame(
            "Google hat kein Bild erstellt und stattdessen mit Text geantwortet:\n\n„10“\n\n"
            .'Bildmodelle antworten so, wenn eine Anfrage wie eine Frage klingt oder wenn sie dieses Bild nicht erstellen. '
            .'Versuche es mit einem anderen Bildmodell.',
            $captured,
        );
    }

    public function testProviderExceptionOnSubmitMarksFailedAndDoesNotThrow(): void
    {
        $job = $this->job(MediaJob::STATUS_QUEUED);
        $job->setPrompt('p');
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->method('startVideoGeneration')
            ->willThrowException(new \RuntimeException('boom'));

        $this->jobService->expects(self::once())->method('markFailed')->willReturn(true);
        $this->jobService->expects(self::never())->method('markRunning');
        $this->dispatcher->expects(self::never())->method('dispatch');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));
    }

    public function testPastDeadlineJobIsTimedOutAndProviderCancelled(): void
    {
        $job = $this->job(MediaJob::STATUS_RUNNING);
        $job->setProviderRef('op-1');
        $job->setDeadlineAt(time() - 5);
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->expects(self::once())
            ->method('cancelVideoOperation')
            ->with('op-1', 'higgsfield', 7, new IsType(NativeType::Array));
        $this->jobService->expects(self::once())->method('markTimedOut')->with($job, new IsType(NativeType::String))->willReturn(true);

        // A timed-out job must not poll or re-dispatch.
        $this->aiFacade->expects(self::never())->method('pollVideoOperation');
        $this->dispatcher->expects(self::never())->method('dispatch');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));
    }

    public function testTerminalJobIsIgnored(): void
    {
        $job = $this->job(MediaJob::STATUS_COMPLETED);
        $this->jobService->method('findByKey')->willReturn($job);

        $this->aiFacade->expects(self::never())->method('startVideoGeneration');
        $this->aiFacade->expects(self::never())->method('pollVideoOperation');
        $this->dispatcher->expects(self::never())->method('dispatch');

        $this->handler->__invoke(new AdvanceMediaJobCommand($job->getJobKey()));
    }

    public function testMissingJobIsIgnored(): void
    {
        $this->jobService->method('findByKey')->willReturn(null);

        $this->aiFacade->expects(self::never())->method('startVideoGeneration');
        $this->dispatcher->expects(self::never())->method('dispatch');

        $this->handler->__invoke(new AdvanceMediaJobCommand('does-not-exist'));
    }

    public function testLockNotAcquiredReDispatchesWithoutTouchingTheJob(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(false);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($lock);

        $handler = new AdvanceMediaJobCommandHandler(
            $this->jobService,
            $this->dispatcher,
            $this->config,
            $this->messageSync,
            $this->aiFacade,
            new MediaErrorMessageBuilder(),
            new UserUploadPathBuilder(),
            $this->syncGenerator,
            $lockFactory,
            new NullLogger(),
            $this->uploadDir,
        );

        // Lock held by a concurrent advance — must NOT touch the job, but must
        // re-dispatch so the step is never silently lost.
        $this->jobService->expects(self::never())->method('findByKey');
        $this->dispatcher->expects(self::once())
            ->method('dispatchKey')
            ->with('locked', self::greaterThan(0));

        $handler->__invoke(new AdvanceMediaJobCommand('locked'));
    }

    private function job(string $status): MediaJob
    {
        $job = new MediaJob();
        $job->setUserId(7)
            ->setType(MediaJob::TYPE_VIDEO)
            ->setProvider('higgsfield')
            ->setModel('dop')
            ->setStatus($status);

        return $job;
    }

    private function removeDir(string $dir): void
    {
        $items = scandir($dir);
        if (false === $items) {
            return;
        }
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $path = $dir.'/'.$item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
