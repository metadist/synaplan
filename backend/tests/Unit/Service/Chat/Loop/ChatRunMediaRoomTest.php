<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\User;
use App\Service\Chat\Loop\ChatRunMediaRoom;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobCanceller;
use App\Service\Media\MediaJobConfig;
use App\Service\Media\MediaJobService;
use App\Service\RateLimitService;
use PHPUnit\Framework\TestCase;

/**
 * Nothing counts the files of one run. The account's jobs at the same time
 * and what its plan has left decide whether one more may start now.
 */
final class ChatRunMediaRoomTest extends TestCase
{
    private const USER_ID = 7;

    /** @var list<string> the kinds of the account's jobs that have not ended */
    private array $active = [];

    private int $ceiling = 16;

    /** @var array<string, mixed> what the plan answers for the asked limit */
    private array $plan = ['allowed' => true, 'limit' => \PHP_INT_MAX, 'used' => 0, 'remaining' => \PHP_INT_MAX];

    /** @var list<string> the limits that were asked */
    private array $asked = [];

    public function testAnAccountWithoutAPlanLimitIsHeldOnlyByItsJobsAtTheSameTime(): void
    {
        $this->active = array_fill(0, 15, MediaJob::TYPE_VIDEO);
        self::assertTrue($this->free(MediaJob::TYPE_VIDEO));

        $this->active[] = MediaJob::TYPE_IMAGE;
        self::assertFalse($this->free(MediaJob::TYPE_VIDEO), 'The operator\'s ceiling counts every kind.');
    }

    public function testJobsStillBeingMadeAreHeldAgainstWhatThePlanHasLeft(): void
    {
        $this->plan = ['allowed' => true, 'limit' => 10, 'used' => 7, 'remaining' => 3];

        $this->active = [MediaJob::TYPE_VIDEO, MediaJob::TYPE_VIDEO, MediaJob::TYPE_IMAGE];
        self::assertTrue($this->free(MediaJob::TYPE_VIDEO), 'Two films are being made and the plan pays for three.');

        $this->active[] = MediaJob::TYPE_VIDEO;
        self::assertFalse($this->free(MediaJob::TYPE_VIDEO), 'A fourth film would be more than the plan pays for.');
        self::assertSame(['VIDEOS', 'VIDEOS'], $this->asked);
    }

    public function testTheTighterOfTheHourlyAndMonthlyLimitCounts(): void
    {
        $this->plan = ['allowed' => true, 'limit' => 100, 'used' => 10, 'remaining' => 90, 'hourly' => ['allowed' => true, 'limit' => 5, 'used' => 3, 'remaining' => 2]];
        $this->active = [MediaJob::TYPE_AUDIO, MediaJob::TYPE_AUDIO];

        self::assertFalse($this->free(MediaJob::TYPE_AUDIO));
        self::assertSame(['AUDIOS'], $this->asked);
    }

    public function testWithNoneBeingMadeThePlansOwnCheckAnswers(): void
    {
        $this->plan = ['allowed' => false, 'limit' => 10, 'used' => 10, 'remaining' => 0];

        self::assertTrue($this->free(MediaJob::TYPE_IMAGE), 'The start goes on to the plan check, which refuses with its reason.');
        self::assertSame([], $this->asked);
    }

    public function testAStoppedJobIsCancelledThroughTheCancellerSoAFilmStopsAtItsProviderToo(): void
    {
        $job = (new MediaJob())->setUserId(self::USER_ID)->setType(MediaJob::TYPE_VIDEO);
        $jobs = $this->createStub(MediaJobService::class);
        $jobs->method('findForUser')->willReturnCallback(static fn (string $key, int $userId): ?MediaJob => 'job-1' === $key && self::USER_ID === $userId ? $job : null);
        $canceller = $this->createMock(MediaJobCanceller::class);
        $canceller->expects(self::once())->method('cancel')->with(self::identicalTo($job));
        $room = new ChatRunMediaRoom($jobs, $this->createStub(MediaJobConfig::class), $this->createStub(RateLimitService::class), $canceller);

        $room->cancel(self::USER_ID, 'job-1');
        $room->cancel(self::USER_ID, 'gone');
        $room->cancel(8, 'job-1');
    }

    private function free(string $kind): bool
    {
        $jobs = $this->createStub(MediaJobService::class);
        $jobs->method('findActiveForUser')->willReturnCallback(fn (int $userId): array => self::USER_ID === $userId
            ? array_map(static fn (string $type): MediaJob => (new MediaJob())->setUserId(self::USER_ID)->setType($type), $this->active)
            : []);
        $config = $this->createStub(MediaJobConfig::class);
        $config->method('maxActiveJobsPerUser')->willReturnCallback(fn (): int => $this->ceiling);
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('checkLimit')->willReturnCallback(function (User $user, string $action): array {
            $this->asked[] = $action;

            return $this->plan;
        });
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);

        return (new ChatRunMediaRoom($jobs, $config, $limits, $this->createStub(MediaJobCanceller::class)))->free($user, $kind);
    }
}
