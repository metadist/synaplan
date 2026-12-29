<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Stream;

use App\Entity\Message;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Chat\Stream\StreamCaller;
use App\Service\Chat\Stream\StreamTurnOptions;
use App\Service\Chat\Stream\StreamTurnRequest;
use App\Service\Chat\Stream\StreamTurnState;
use App\Service\Chat\Stream\StreamUsage;
use App\Service\Chat\Stream\StreamUsageRecorder;
use App\Service\Chat\Stream\StreamUserInput;
use App\Service\Infrastructure\PerfTimer;
use App\Service\Media\MediaJob;
use App\Service\Media\MediaJobBillingReceipt;
use App\Service\Media\MediaJobService;
use App\Service\Media\MediaJobUsageRecorder;
use App\Service\RateLimitService;
use App\Service\Usage\LegacyUsageWriter;
use App\Service\Usage\RecordedUsage;
use App\Service\Usage\UsageStatsService;
use App\Service\Usage\UsageTaximeterConfig;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The media row of a web turn (#4139). The plan counts rows: a file a job in
 * the background makes has the job's row, and the turn adds none.
 */
final class StreamUsageRecorderMediaTest extends TestCase
{
    private const USER_ID = 7;

    /** @var list<string> the action of each usage row, in the order written */
    private array $rows = [];

    private RateLimitService $limits;

    protected function setUp(): void
    {
        LegacyUsageWriter::bind(null);
        $limits = $this->createStub(RateLimitService::class);
        $limits->method('recordUsage')->willReturnCallback(function (User $user, string $action): RecordedUsage {
            $this->rows[] = $action;

            return new RecordedUsage('0.012000', '0.010000', 0, 0, 0);
        });
        $this->limits = $limits;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function media(): iterable
    {
        yield 'an audio' => [MediaJob::TYPE_AUDIO, 'AUDIOS'];
        yield 'an image' => [MediaJob::TYPE_IMAGE, 'IMAGES'];
        yield 'a film' => [MediaJob::TYPE_VIDEO, 'VIDEOS'];
    }

    #[DataProvider('media')]
    public function testAFileAJobMakesIsCountedOnceByTheJob(string $type, string $action): void
    {
        $usage = $this->endTurn($this->detached($type));

        self::assertSame(['MESSAGES'], $this->rows, 'The turn counts its answer, not the file that is not made yet.');
        self::assertSame([], $usage->extra);

        $this->jobRecorder()->record($this->job($type, MediaJob::STATUS_COMPLETED));

        self::assertSame(['MESSAGES', $action], $this->rows);
    }

    #[DataProvider('media')]
    public function testAJobThatFailsLeavesNoRow(string $type, string $action): void
    {
        $this->endTurn($this->detached($type));
        $this->jobRecorder()->record($this->job($type, MediaJob::STATUS_FAILED));

        self::assertNotContains($action, $this->rows, 'Nothing was made.');
        self::assertSame(['MESSAGES'], $this->rows);
    }

    #[DataProvider('media')]
    public function testAFileTheTurnMadeItselfIsCountedByTheTurn(string $type, string $action): void
    {
        $usage = $this->endTurn(['provider' => 'google', 'model' => 'a-model', 'model_id' => 451, 'media_type' => $type, 'media_usage' => ['characters' => 22]]);

        self::assertSame(['MESSAGES', $action], $this->rows);
        self::assertSame([strtoupper($type)], array_column($usage->extra, 'kind'));
    }

    /** The handler billed the render the moment the provider did (#1146). */
    public function testAFileTheHandlerAlreadyCountedIsNotCountedAgain(): void
    {
        $this->endTurn(['media_type' => 'image', 'usage_recorded' => true, 'media_recorded_usage' => new RecordedUsage('0.044000', '0.040000', 0, 0, 0)]);

        self::assertSame(['MESSAGES'], $this->rows);
    }

    /**
     * What `MediaJobDetach::detach()` hands the turn for a job it queued.
     *
     * @return array<string, mixed>
     */
    private function detached(string $type): array
    {
        return [
            'provider' => 'google',
            'model' => 'a-model',
            'model_id' => 451,
            'media_prompt' => 'Guten Morgen zusammen.',
            'media_type' => $type,
            'media_job' => ['job_id' => 'job-1', 'type' => $type, 'state' => 'running'],
        ];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function endTurn(array $metadata): StreamUsage
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(self::USER_ID);
        $turn = new StreamTurnRequest(
            caller: new StreamCaller($user, 'en'),
            chatId: '3',
            trackId: '4242',
            input: new StreamUserInput('/tts Guten Morgen zusammen.'),
            options: new StreamTurnOptions(),
        );
        $state = new StreamTurnState($turn, new PerfTimer(), ['id' => null, 'name' => null, 'provider' => null]);
        $state->incoming = (new Message())->setUserId(self::USER_ID)->setProviderIndex('WEB')->setText('/tts Guten Morgen zusammen.');
        $recorder = new StreamUsageRecorder($this->limits, $this->createStub(UsageStatsService::class), $this->createStub(UsageTaximeterConfig::class), $this->createStub(EntityManagerInterface::class));

        return $recorder->recordStreamedReply($turn, $state, new Message(), $metadata, [], '', null);
    }

    private function jobRecorder(): MediaJobUsageRecorder
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn($this->createStub(User::class));

        $receipts = $this->createStub(MediaJobBillingReceipt::class);
        $receipts->method('claim')->willReturn(true);

        return new MediaJobUsageRecorder($this->limits, $users, $this->createStub(MediaJobService::class), new NullLogger(), $receipts);
    }

    private function job(string $type, string $status): MediaJob
    {
        return (new MediaJob())
            ->setUserId(self::USER_ID)
            ->setType($type)
            ->setProvider('google')
            ->setModel('a-model')
            ->setModelId(451)
            ->setOptions(['media_usage' => ['characters' => 22]])
            ->setStatus($status);
    }
}
