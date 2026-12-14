<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Agent;

use App\Entity\Agent;
use App\Entity\User;
use App\Service\Agent\AgentAccess;
use App\Service\Agent\AgentSerializer;
use App\Service\Agent\AgentService;
use App\Service\Agent\DesktopAssistantLister;
use App\Service\Agent\Exception\AgentNotAccessibleException;
use App\Service\Iam\ShareService;
use PHPUnit\Framework\TestCase;

final class DesktopAssistantListerTest extends TestCase
{
    public function testASharedAssistantThatWasNeverPublishedIsNotRunnable(): void
    {
        $agent = $this->agent(ownerId: 9, published: false);

        self::assertNull($this->lister($agent)->oneRunnable($this->user(4), 12));
    }

    public function testASharedPublishedAssistantIsRunnable(): void
    {
        $agent = $this->agent(ownerId: 9, published: true);

        self::assertSame(['id' => 12], $this->lister($agent)->oneRunnable($this->user(4), 12));
    }

    public function testTheOwnerSeesTheirUnpublishedAssistant(): void
    {
        $agent = $this->agent(ownerId: 4, published: false);

        self::assertSame(['id' => 12], $this->lister($agent)->oneRunnable($this->user(4), 12));
    }

    public function testAnAssistantTheCallerMayNotUseIsNotFound(): void
    {
        $access = $this->createMock(AgentAccess::class);
        $access->method('require')->willThrowException(AgentNotAccessibleException::forId(12));

        self::assertNull($this->listerWith($access)->oneRunnable($this->user(4), 12));
    }

    public function testADatabaseFailureIsNotHiddenAsNotFound(): void
    {
        $access = $this->createMock(AgentAccess::class);
        $access->method('require')->willThrowException(new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused'));

        $this->expectException(\RuntimeException::class);
        $this->listerWith($access)->oneRunnable($this->user(4), 12);
    }

    private function agent(int $ownerId, bool $published): Agent
    {
        $agent = $this->createMock(Agent::class);
        $agent->method('isArchived')->willReturn(false);
        $agent->method('isPaused')->willReturn(false);
        $agent->method('getOwnerId')->willReturn($ownerId);
        $agent->method('hasPublishedVersion')->willReturn($published);
        $agent->method('getDraft')->willReturn([]);

        return $agent;
    }

    private function user(int $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);

        return $user;
    }

    private function lister(Agent $agent): DesktopAssistantLister
    {
        $access = $this->createMock(AgentAccess::class);
        $access->method('require')->willReturn($agent);

        return $this->listerWith($access);
    }

    private function listerWith(AgentAccess $access): DesktopAssistantLister
    {
        $serializer = $this->createMock(AgentSerializer::class);
        $serializer->method('publicView')->willReturn(['id' => 12]);

        return new DesktopAssistantLister(
            $this->createMock(AgentService::class),
            $access,
            $serializer,
            $this->createMock(ShareService::class),
        );
    }
}
