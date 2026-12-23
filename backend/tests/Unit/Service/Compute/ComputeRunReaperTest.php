<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Compute;

use App\Entity\Approval;
use App\Entity\ComputeRun;
use App\Repository\ApprovalRepository;
use App\Repository\ComputeRunRepository;
use App\Repository\ConfigRepository;
use App\Service\Compute\ComputeClient;
use App\Service\Compute\ComputeConfig;
use App\Service\Compute\ComputeRunReaper;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ComputeRunReaperTest extends TestCase
{
    public function testIdleWithoutASidecar(): void
    {
        $runs = $this->createMock(ComputeRunRepository::class);
        $runs->expects(self::never())->method('findStaleOpenRuns');
        $reaper = new ComputeRunReaper($this->config(enabled: false, wired: false), $this->client([]), $runs, $this->approvals(null), new NullLogger());

        self::assertSame(['closed' => 0, 'purged' => 0, 'skipped' => 0], $reaper->reap());
    }

    public function testLostRunClosed(): void
    {
        $stale = $this->makeRun('run-stale', ComputeRun::STATUS_RUNNING);
        $runs = $this->createMock(ComputeRunRepository::class);
        $runs->method('findStaleOpenRuns')->willReturn([$stale]);
        $runs->method('findFinalRunsBetween')->willReturn([]);
        $runs->expects(self::once())->method('save')->with(self::callback(static function (ComputeRun $run): bool {
            return ComputeRun::STATUS_FAILED === $run->getStatus();
        }));

        $seen = [];
        $client = new ComputeClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = $method.' '.$url.' '.($options['normalized_headers']['x-compute-owner'][0] ?? 'no owner');
            if (str_ends_with($url, '/v1/runs/run-stale')) {
                return new MockResponse('{"code":"not_found","message":"no such run","details":null}', ['http_code' => 404]);
            }

            return new MockResponse('', ['http_code' => 204]);
        }), $this->config(enabled: true));

        $reaper = new ComputeRunReaper($this->config(enabled: true), $client, $runs, $this->approvals(null), new NullLogger());
        $result = $reaper->reap();

        self::assertSame(['closed' => 1, 'purged' => 0, 'skipped' => 0], $result);
        self::assertSame(ComputeRun::STATUS_FAILED, $stale->getStatus());
        self::assertContains('DELETE http://compute:8080/v1/runs/run-stale X-Compute-Owner: user:7', $seen);
    }

    public function testStillOpenRunLeftAlone(): void
    {
        $open = $this->makeRun('run-open', ComputeRun::STATUS_RUNNING);
        $runs = $this->createMock(ComputeRunRepository::class);
        $runs->method('findStaleOpenRuns')->willReturn([$open]);
        $runs->method('findFinalRunsBetween')->willReturn([]);
        $runs->expects(self::never())->method('save');

        $client = new ComputeClient(new MockHttpClient(static fn (): MockResponse => new MockResponse((string) json_encode([
            'runId' => 'run-open',
            'status' => 'running',
            'usage' => ['wallMs' => 1, 'cpuSec' => 0.1, 'maxMemoryMb' => 8, 'bytesIn' => 0, 'bytesOut' => 0],
            'truncated' => ['stdout' => false, 'stderr' => false],
        ]), ['http_code' => 200])), $this->config(enabled: true));

        $reaper = new ComputeRunReaper($this->config(enabled: true), $client, $runs, $this->approvals(null), new NullLogger());

        self::assertSame(['closed' => 0, 'purged' => 0, 'skipped' => 0], $reaper->reap());
        self::assertSame(ComputeRun::STATUS_RUNNING, $open->getStatus());
    }

    public function testFinalRunsPurged(): void
    {
        $done = $this->makeRun('run-done', ComputeRun::STATUS_SUCCEEDED);
        $runs = $this->createStub(ComputeRunRepository::class);
        $runs->method('findStaleOpenRuns')->willReturn([]);
        $runs->method('findFinalRunsBetween')->willReturn([$done]);

        $seen = [];
        $client = new ComputeClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen[] = $method.' '.$url.' '.($options['normalized_headers']['x-compute-owner'][0] ?? 'no owner');

            return new MockResponse('', ['http_code' => 204]);
        }), $this->config(enabled: true));

        $reaper = new ComputeRunReaper($this->config(enabled: true), $client, $runs, $this->approvals(null), new NullLogger());

        self::assertSame(['closed' => 0, 'purged' => 1, 'skipped' => 0], $reaper->reap());
        self::assertContains('DELETE http://compute:8080/v1/runs/run-done X-Compute-Owner: user:7', $seen);
    }

    public function testMetadataOnly(): void
    {
        // C5: the reaper reconciles rows; it never opens artefacts.
        $stale = $this->makeRun('run-stale', ComputeRun::STATUS_RUNNING);
        $runs = $this->createStub(ComputeRunRepository::class);
        $runs->method('findStaleOpenRuns')->willReturn([$stale]);
        $runs->method('findFinalRunsBetween')->willReturn([]);

        $seen = [];
        $client = new ComputeClient(new MockHttpClient(static function (string $method, string $url) use (&$seen): MockResponse {
            $seen[] = $url;
            if ('GET' === $method) {
                return new MockResponse('{"code":"not_found","message":"no such run","details":null}', ['http_code' => 404]);
            }

            return new MockResponse('', ['http_code' => 204]);
        }), $this->config(enabled: true));

        $reaper = new ComputeRunReaper($this->config(enabled: true), $client, $runs, $this->approvals(null), new NullLogger());
        $reaper->reap();

        foreach ($seen as $url) {
            self::assertStringNotContainsString('/artefacts', $url);
            self::assertStringNotContainsString('/files', $url);
        }
        self::assertNotEmpty($seen);
    }

    public function testQueuedRunWithoutApprovalClosedWithoutAskingTheSidecar(): void
    {
        $queued = $this->makeRun('q0123456789abcdef01234567', ComputeRun::STATUS_QUEUED);

        $result = $this->reapQueued($queued, null);

        self::assertSame(['closed' => 1, 'purged' => 0, 'skipped' => 0], $result);
        self::assertSame(ComputeRun::STATUS_FAILED, $queued->getStatus());
        self::assertSame('lost', $queued->getReason());
    }

    public function testDeadRowsClosedWhileTheGlobalSwitchIsOff(): void
    {
        // File work can be on for one group only; its members' rows still get closed.
        $queued = $this->makeRun('q0123456789abcdef01234567', ComputeRun::STATUS_QUEUED);

        $result = $this->reapQueued($queued, null, globalSwitchOn: false);

        self::assertSame(['closed' => 1, 'purged' => 0, 'skipped' => 0], $result);
        self::assertSame(ComputeRun::STATUS_FAILED, $queued->getStatus());
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function pendingApprovalDeadlines(): iterable
    {
        yield 'before its deadline' => [3600];
        // Approving does not check the deadline; the hourly expiry ends it.
        yield 'past its deadline, not yet expired' => [-1];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pendingApprovalDeadlines')]
    public function testQueuedRunKeptWhileItsApprovalIsPending(int $expiresIn): void
    {
        $queued = $this->makeRun('q0123456789abcdef01234567', ComputeRun::STATUS_QUEUED, approvalId: 41);
        $approval = new Approval(7, 'task_run:5:n1', 'code_run', 'write', time() + $expiresIn);

        $result = $this->reapQueued($queued, $approval);

        self::assertSame(['closed' => 0, 'purged' => 0, 'skipped' => 0], $result);
        self::assertSame(ComputeRun::STATUS_QUEUED, $queued->getStatus());
    }

    public function testQueuedRunKeptRightAfterItsApprovalWasGiven(): void
    {
        $queued = $this->makeRun('q0123456789abcdef01234567', ComputeRun::STATUS_QUEUED, approvalId: 41);
        $approval = new Approval(7, 'task_run:5:n1', 'code_run', 'write', time() + 3600);
        $approval->markApproved(7);

        $result = $this->reapQueued($queued, $approval);

        self::assertSame(['closed' => 0, 'purged' => 0, 'skipped' => 0], $result);
        self::assertSame(ComputeRun::STATUS_QUEUED, $queued->getStatus());
    }

    /**
     * @return iterable<string, array{\Closure(Approval): void}>
     */
    public static function approvalsNobodyCanGiveAnyMore(): iterable
    {
        yield 'rejected' => [static fn (Approval $a) => $a->markRejected(7)];
        yield 'expired' => [static fn (Approval $a) => $a->markExpired()];
    }

    /**
     * @param \Closure(Approval): void $decide
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('approvalsNobodyCanGiveAnyMore')]
    public function testQueuedRunCancelledWhenItsApprovalWasNotGiven(\Closure $decide): void
    {
        $queued = $this->makeRun('q0123456789abcdef01234567', ComputeRun::STATUS_QUEUED, approvalId: 41);
        $approval = new Approval(7, 'chat:0', 'code_run', 'write', time() + 3600);
        $decide($approval);

        $result = $this->reapQueued($queued, $approval);

        self::assertSame(['closed' => 1, 'purged' => 0, 'skipped' => 0], $result);
        self::assertSame(ComputeRun::STATUS_CANCELLED, $queued->getStatus());
        self::assertSame('not_approved', $queued->getReason());
    }

    public function testQueuedRunClosedWhenItsApprovalEndedWithoutStartingIt(): void
    {
        $queued = $this->makeRun('q0123456789abcdef01234567', ComputeRun::STATUS_QUEUED, approvalId: 41);
        $approval = new Approval(7, 'chat:2751', 'code_run', 'write', time() + 3600);
        $approval->markFailed('chat_execution_unsupported');

        $this->reapQueued($queued, $approval);

        self::assertSame(ComputeRun::STATUS_FAILED, $queued->getStatus());
        self::assertSame('lost', $queued->getReason());
    }

    public function testQueuedRunClosedWhenItsApprovalIsGone(): void
    {
        $queued = $this->makeRun('q0123456789abcdef01234567', ComputeRun::STATUS_QUEUED, approvalId: 41);

        $this->reapQueued($queued, null);

        self::assertSame(ComputeRun::STATUS_FAILED, $queued->getStatus());
        self::assertSame('lost', $queued->getReason());
    }

    public function testPurgeAsksOnlyForRunsThatFinishedInTheLastWindow(): void
    {
        $runs = $this->createMock(ComputeRunRepository::class);
        $runs->method('findStaleOpenRuns')->willReturn([]);
        $runs->expects(self::once())->method('findFinalRunsBetween')->with(
            self::callback(static fn (\DateTimeImmutable $from): bool => abs($from->getTimestamp() - (time() - 1200)) <= 5),
            self::callback(static fn (\DateTimeImmutable $before): bool => abs($before->getTimestamp() - (time() - 600)) <= 5),
        )->willReturn([]);

        $reaper = new ComputeRunReaper($this->config(enabled: true), $this->client([]), $runs, $this->approvals(null), new NullLogger());

        self::assertSame(['closed' => 0, 'purged' => 0, 'skipped' => 0], $reaper->reap());
    }

    /**
     * @return array{closed: int, purged: int, skipped: int}
     */
    private function reapQueued(ComputeRun $queued, ?Approval $approval, bool $globalSwitchOn = true): array
    {
        $runs = $this->createStub(ComputeRunRepository::class);
        $runs->method('findStaleOpenRuns')->willReturn([$queued]);
        $runs->method('findFinalRunsBetween')->willReturn([]);

        // A queued row carries a placeholder id the sidecar never saw.
        $client = new ComputeClient(new MockHttpClient(static function (string $method, string $url): MockResponse {
            self::fail('The sidecar was asked about a queued row: '.$method.' '.$url);
        }), $this->config(enabled: true));

        return (new ComputeRunReaper($this->config(enabled: $globalSwitchOn), $client, $runs, $this->approvals($approval), new NullLogger()))->reap();
    }

    private function approvals(?Approval $approval): ApprovalRepository
    {
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);

        return $approvals;
    }

    private function makeRun(string $runId, string $status, ?int $approvalId = null): ComputeRun
    {
        $run = new ComputeRun(7, $runId, 'chat', 'python', 'main.py', []);
        $run->setStatus($status);
        $run->setApprovalId($approvalId);

        return $run;
    }

    private function config(bool $enabled, bool $wired = true): ComputeConfig
    {
        $repo = $this->createStub(ConfigRepository::class);
        $repo->method('getValue')->willReturnCallback(
            static fn (int $ownerId, string $group, string $setting): ?string => 'ENABLED' === $setting && $enabled ? '1' : null
        );

        return new ComputeConfig($repo, $wired ? 'http://compute:8080' : '', $wired ? 'token-token-token-token-token-32b' : '');
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function client(array $responses): ComputeClient
    {
        return new ComputeClient(new MockHttpClient($responses), $this->config(enabled: true));
    }
}
