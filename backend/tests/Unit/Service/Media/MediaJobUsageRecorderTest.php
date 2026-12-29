<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Media;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Infrastructure\RedisService;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobBillingReceipt;
use App\Service\Media\MediaJobService;
use App\Service\Media\MediaJobUsageRecorder;
use App\Service\RateLimitService;
use App\Service\Usage\RecordedUsage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Sprint E (#1146): a detached media job must record billable usage on
 * completion (the inline path's billing never runs for it). Only `completed`
 * is billed — failed/cancelled/timed-out are never charged (provider refund
 * rules) — and recording is idempotent so a re-sync can't double-bill.
 */
final class MediaJobUsageRecorderTest extends TestCase
{
    private RateLimitService&MockObject $rateLimit;
    private UserRepository&MockObject $users;
    private MediaJobService&MockObject $jobService;
    private MediaJobUsageRecorder $recorder;

    /** @var array<string, string> what the receipts hold, by key */
    private array $kept = [];
    private bool $storeAnswers = true;

    protected function setUp(): void
    {
        $this->rateLimit = $this->createMock(RateLimitService::class);
        $this->users = $this->createMock(UserRepository::class);
        $this->jobService = $this->createMock(MediaJobService::class);
        $this->recorder = new MediaJobUsageRecorder(
            $this->rateLimit,
            $this->users,
            $this->jobService,
            new NullLogger(),
            new MediaJobBillingReceipt($this->keyStore()),
        );
    }

    /** The four commands a receipt uses, on an array: set-if-absent is what makes it atomic in Redis. */
    private function keyStore(): RedisService
    {
        $redis = $this->createStub(RedisService::class);
        $redis->method('trySetIfAbsent')->willReturnCallback(function (string $key, string $value): ?bool {
            if (!$this->storeAnswers) {
                return null;
            }
            if (isset($this->kept[$key])) {
                return false;
            }
            $this->kept[$key] = $value;

            return true;
        });
        $redis->method('set')->willReturnCallback(function (string $key, string $value): bool {
            $this->kept[$key] = $value;

            return true;
        });
        $redis->method('get')->willReturnCallback(fn (string $key): ?string => $this->kept[$key] ?? null);
        $redis->method('delete')->willReturnCallback(function (string $key): bool {
            unset($this->kept[$key]);

            return true;
        });

        return $redis;
    }

    /** The job as a later sync loads it: the store kept nothing a finished job was given afterwards. */
    private static function fromTheStore(MediaJob $job): MediaJob
    {
        $snapshot = $job->toArray();
        unset($snapshot['options']['_usage_recorded'], $snapshot['options']['_usage_charged_cost']);

        return MediaJob::fromArray($snapshot);
    }

    /**
     * A finished job is synced again from the store by every status poll, and
     * the store keeps no mark on it. The receipt is what makes the second
     * sync write nothing, and what tells it the cost of the first.
     */
    public function testAJobLoadedAgainFromTheStoreIsNotBilledASecondTime(): void
    {
        $this->users->method('find')->willReturn($this->createStub(User::class));
        $this->rateLimit->expects(self::once())->method('recordUsage')
            ->willReturn(new RecordedUsage('0.048000', '0.040000', 0, 0, 0));
        $job = (new MediaJob())->setUserId(7)->setType(MediaJob::TYPE_IMAGE)->setProvider('openai')->setStatus(MediaJob::STATUS_COMPLETED);

        self::assertNotNull($this->recorder->record($job));
        $again = self::fromTheStore($job);
        self::assertArrayNotHasKey('_usage_recorded', $again->getOptions());

        self::assertNull($this->recorder->record($again));
        self::assertNull($this->recorder->record(self::fromTheStore($job)));
        self::assertSame('0.048000', $this->recorder->chargedCost($again), 'a later sync still learns what the job cost');
        self::assertNull($this->recorder->chargedCost((new MediaJob())->setUserId(7)), 'a job without a row has no cost');
    }

    /** Two syncs at once: the one that does not get the receipt writes nothing, also before the other has finished. */
    public function testASyncThatDoesNotGetTheReceiptWritesNothing(): void
    {
        $this->users->method('find')->willReturn($this->createStub(User::class));
        $job = (new MediaJob())->setUserId(7)->setType(MediaJob::TYPE_IMAGE)->setProvider('openai')->setStatus(MediaJob::STATUS_COMPLETED);
        $inner = null;
        $this->rateLimit->expects(self::once())->method('recordUsage')
            ->willReturnCallback(function () use ($job, &$inner): RecordedUsage {
                // The poll arrives while the worker's row is being written.
                $inner = $this->recorder->record(self::fromTheStore($job));

                return new RecordedUsage('0.048000', '0.040000', 0, 0, 0);
            });

        self::assertNotNull($this->recorder->record($job));
        self::assertNull($inner);
    }

    /** A row that could not be written gives the receipt back: the next sync writes it. */
    public function testARowThatFailedIsWrittenByTheNextSync(): void
    {
        $this->users->method('find')->willReturn($this->createStub(User::class));
        $calls = 0;
        $this->rateLimit->expects(self::exactly(2))->method('recordUsage')
            ->willReturnCallback(static function () use (&$calls): RecordedUsage {
                if (1 === ++$calls) {
                    throw new \RuntimeException('database is away');
                }

                return new RecordedUsage('0.048000', '0.040000', 0, 0, 0);
            });
        $job = (new MediaJob())->setUserId(7)->setType(MediaJob::TYPE_IMAGE)->setProvider('openai')->setStatus(MediaJob::STATUS_COMPLETED);

        self::assertNull($this->recorder->record($job));
        self::assertSame([], $this->kept);
        self::assertNotNull($this->recorder->record(self::fromTheStore($job)));
        self::assertNull($this->recorder->record(self::fromTheStore($job)));
    }

    /** No receipt, no row: a store that does not answer must not end in a row per sync. */
    public function testNothingIsBilledWhileTheReceiptCannotBeTaken(): void
    {
        $this->users->method('find')->willReturn($this->createStub(User::class));
        $this->rateLimit->expects(self::never())->method('recordUsage');
        $this->storeAnswers = false;

        $job = (new MediaJob())->setUserId(7)->setType(MediaJob::TYPE_IMAGE)->setProvider('openai')->setStatus(MediaJob::STATUS_COMPLETED);

        self::assertNull($this->recorder->record($job));
    }

    /** A job that is not billed takes no receipt: one that fails now and is recovered later can still be billed. */
    public function testAJobThatIsNotBilledTakesNoReceipt(): void
    {
        $this->users->method('find')->willReturn(null);

        $this->recorder->record((new MediaJob())->setUserId(7)->setType(MediaJob::TYPE_VIDEO)->setProvider('google')->setStatus(MediaJob::STATUS_FAILED));
        $this->recorder->record((new MediaJob())->setUserId(0)->setType(MediaJob::TYPE_VIDEO)->setProvider('google')->setStatus(MediaJob::STATUS_COMPLETED));
        $this->recorder->record((new MediaJob())->setUserId(9)->setType(MediaJob::TYPE_VIDEO)->setProvider('google')->setStatus(MediaJob::STATUS_COMPLETED));

        self::assertSame([], $this->kept);
    }

    public function testBillsCompletedVideoOnceWithItsMediaUsage(): void
    {
        $this->users->expects(self::any())->method('find')->with(7)->willReturn($this->createMock(User::class));

        $job = (new MediaJob())
            ->setUserId(7)
            ->setType(MediaJob::TYPE_VIDEO)
            ->setProvider('google')
            ->setModel('veo')
            ->setModelId(195)
            ->setOptions(['media_usage' => ['duration_seconds' => 8.0]])
            ->setStatus(MediaJob::STATUS_COMPLETED);

        $captured = null;
        $this->rateLimit->expects(self::once())
            ->method('recordUsage')
            ->willReturnCallback(function (User $u, string $action, array $meta) use (&$captured): RecordedUsage {
                $captured = ['action' => $action, 'meta' => $meta];

                return new RecordedUsage('0.000000', '0.000000', 0, 0, 0);
            });
        // The job is flagged + persisted so a re-sync won't double-bill.
        $this->jobService->expects(self::once())->method('save')->with($job);

        $this->recorder->record($job);

        self::assertSame('VIDEOS', $captured['action']);
        self::assertSame(['duration_seconds' => 8.0], $captured['meta']['media_usage']);
        self::assertTrue($job->getOptions()['_usage_recorded']);
    }

    public function testMapsTypeToBillingAction(): void
    {
        $this->users->method('find')->willReturn($this->createMock(User::class));

        $actions = [];
        $this->rateLimit->method('recordUsage')->willReturnCallback(
            function (User $u, string $action) use (&$actions): RecordedUsage {
                $actions[] = $action;

                return new RecordedUsage('0.000000', '0.000000', 0, 0, 0);
            }
        );

        foreach ([MediaJob::TYPE_IMAGE => 'IMAGES', MediaJob::TYPE_AUDIO => 'AUDIOS'] as $type => $expected) {
            $job = (new MediaJob())->setUserId(7)->setType($type)->setProvider('p')->setStatus(MediaJob::STATUS_COMPLETED);
            $this->recorder->record($job);
        }

        self::assertSame(['IMAGES', 'AUDIOS'], $actions);
    }

    public function testDoesNotBillFailedCancelledOrTimedOut(): void
    {
        $this->rateLimit->expects(self::never())->method('recordUsage');

        foreach ([MediaJob::STATUS_FAILED, MediaJob::STATUS_CANCELLED, MediaJob::STATUS_TIMED_OUT] as $status) {
            $job = (new MediaJob())->setUserId(7)->setType(MediaJob::TYPE_VIDEO)->setProvider('google')->setStatus($status);
            $this->recorder->record($job);
        }
    }

    public function testIdempotentWhenAlreadyRecorded(): void
    {
        $this->rateLimit->expects(self::never())->method('recordUsage');

        $job = (new MediaJob())
            ->setUserId(7)
            ->setType(MediaJob::TYPE_VIDEO)
            ->setProvider('google')
            ->setOptions(['_usage_recorded' => true])
            ->setStatus(MediaJob::STATUS_COMPLETED);

        $this->recorder->record($job);
    }

    public function testDoesNotBillAnonymousOrUnknownUser(): void
    {
        $this->rateLimit->expects(self::never())->method('recordUsage');

        $anon = (new MediaJob())->setUserId(0)->setType(MediaJob::TYPE_VIDEO)->setProvider('g')->setStatus(MediaJob::STATUS_COMPLETED);
        $this->recorder->record($anon);

        $this->users->expects(self::any())->method('find')->with(99)->willReturn(null);
        $missing = (new MediaJob())->setUserId(99)->setType(MediaJob::TYPE_VIDEO)->setProvider('g')->setStatus(MediaJob::STATUS_COMPLETED);
        $this->recorder->record($missing);
    }
}
