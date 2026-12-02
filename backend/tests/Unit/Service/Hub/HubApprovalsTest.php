<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Entity\Approval;
use App\Repository\ApprovalRepository;
use App\Service\Hub\HubApprovals;
use App\Service\Tool\ApprovalReference;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use PHPUnit\Framework\TestCase;

final class HubApprovalsTest extends TestCase
{
    public function testTheSameCallInAnyKeyOrderNamesTheSameRequester(): void
    {
        $one = HubApprovals::requesterFor('mcp:95:search', ['query' => 'a', 'filters' => ['year' => 2026, 'type' => 'pdf'], 'ids' => [3, 1]]);
        $two = HubApprovals::requesterFor('mcp:95:search', ['filters' => ['type' => 'pdf', 'year' => 2026], 'ids' => [3, 1], 'query' => 'a']);

        self::assertSame($one, $two);
        self::assertSame(68, strlen($one), 'fits BREQUESTEDBY');
        self::assertNotSame($one, HubApprovals::requesterFor('mcp:95:search', ['query' => 'a', 'filters' => ['year' => 2026, 'type' => 'pdf'], 'ids' => [1, 3]]), 'a list keeps its order');
        self::assertNotSame($one, HubApprovals::requesterFor('mcp:95:delete', ['query' => 'a', 'filters' => ['year' => 2026, 'type' => 'pdf'], 'ids' => [3, 1]]));
        self::assertSame(ApprovalReference::KIND_HUB, ApprovalReference::parse($one)->kind);
    }

    public function testAnOpenApprovalIsUndecidedOrDecidedAndStillAlive(): void
    {
        $now = 1_000_000;
        $approval = new Approval(7, 'hub:x', 'mcp:95:search', 'read', $now + 10);

        self::assertTrue(HubApprovals::isOpen($approval, $now));
        $approval->markRejected(7);
        self::assertTrue(HubApprovals::isOpen($approval, $now));
        self::assertFalse(HubApprovals::isOpen($approval, $now + 11), 'after its lifetime a new request may ask again');
        $approval->markExecuted('mcp:95:search');
        self::assertFalse(HubApprovals::isOpen($approval, $now));
    }

    public function testOnlyAnApprovedRowCanBeClaimedAndARunThatNeverReachedTheToolFails(): void
    {
        $repository = $this->createMock(ApprovalRepository::class);
        $repository->expects(self::once())->method('claimApproved')->with(41, 5)->willReturn(true);
        $repository->expects(self::exactly(2))->method('save');
        $approvals = new HubApprovals($repository);
        $pending = $this->approval();

        self::assertFalse($approvals->claim($pending, 5), 'a pending row is never claimed');
        $pending->markApproved(7);
        self::assertTrue($approvals->claim($pending, 5));

        $approvals->settle($pending, new ToolOutcome(ToolOutcomeKind::Failed, 'unreachable', details: ['transport' => true]));
        self::assertSame([Approval::STATUS_FAILED, 'hub_call_failed'], [$pending->getStatus(), $pending->getResultRef()]);

        $answered = $this->approval();
        $approvals->settle($answered, new ToolOutcome(ToolOutcomeKind::Failed, 'no such page', details: ['toolError' => true]));
        self::assertSame([Approval::STATUS_EXECUTED, 'hub'], [$answered->getStatus(), $answered->getResultRef()], 'the tool answered: it ran');
    }

    public function testAPersonSeesOnlyTheirOwnHubApprovals(): void
    {
        $repository = $this->createStub(ApprovalRepository::class);
        $repository->method('findOneForOwner')->willReturnCallback(fn (int $id, int $owner): ?Approval => match ([$id, $owner]) {
            [41, 7] => $this->approval(),
            [42, 7] => new Approval(7, 'chat:9', 'mcp:95:search', 'read', time() + 60),
            default => null,
        });
        $approvals = new HubApprovals($repository);

        self::assertNotNull($approvals->forOwner(7, 41));
        self::assertNull($approvals->forOwner(8, 41));
        self::assertNull($approvals->forOwner(7, 42), 'a chat approval is not the hub\'s to report');
    }

    private function approval(): Approval
    {
        $approval = new Approval(7, 'hub:abc', 'mcp:95:search', 'read', time() + 3600);
        (new \ReflectionProperty($approval, 'id'))->setValue($approval, 41);

        return $approval;
    }
}
