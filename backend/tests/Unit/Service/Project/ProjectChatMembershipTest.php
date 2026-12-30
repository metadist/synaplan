<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Project;

use App\Entity\Chat;
use App\Entity\Project;
use App\Repository\ChatRepository;
use App\Service\Project\ProjectChatMembership;
use App\Service\Project\ProjectException;
use App\Service\Project\ProjectsAccess;
use App\Service\Project\ProjectService;
use App\Service\Project\Sharing\ProjectMembers;
use PHPUnit\Framework\TestCase;

final class ProjectChatMembershipTest extends TestCase
{
    public function testStartCreatesAWebChatOfTheOwnerInTheProject(): void
    {
        $chat = $this->membership()->start($this->project(), 7, '  Tiles  ');

        self::assertSame(7, $chat->getUserId());
        self::assertSame(42, $chat->getProjectId());
        self::assertSame('Tiles', $chat->getTitle());
    }

    public function testAChatOfAnotherChannelCannotJoin(): void
    {
        $chat = (new Chat())->setUserId(7)->setSource('whatsapp');

        $this->expectExceptionCode(ProjectException::INVALID);
        $this->membership()->move($chat, 'u-1');
    }

    public function testLeavingClearsTheProject(): void
    {
        $chat = (new Chat())->setUserId(7)->setProjectId(42);

        $this->membership()->move($chat, null);

        self::assertNull($chat->getProjectId());
    }

    public function testAdminsOnlyKeepsAMembersChatOut(): void
    {
        $chat = (new Chat())->setUserId(7);

        try {
            $this->membership(allowed: false)->move($chat, 'u-1');
            self::fail('A member joined a project while projects are for admins only.');
        } catch (ProjectException $e) {
            self::assertSame(ProjectException::NOT_FOUND, $e->getCode());
        }
        self::assertNull($chat->getProjectId());
    }

    public function testAMemberCanStillLeaveWhileProjectsAreForAdminsOnly(): void
    {
        $chat = (new Chat())->setUserId(7)->setProjectId(42);

        $this->membership(allowed: false)->move($chat, null);

        self::assertNull($chat->getProjectId());
    }

    private function project(): Project
    {
        $project = new Project(7, 'Kitchen', 'u-1', 'project:u-1');
        (new \ReflectionProperty(Project::class, 'id'))->setValue($project, 42);

        return $project;
    }

    private function membership(bool $allowed = true): ProjectChatMembership
    {
        $projects = $this->createStub(ProjectService::class);
        $projects->method('get')->willReturn($this->project());
        $access = $this->createStub(ProjectsAccess::class);
        $access->method('allowsOwner')->willReturn($allowed);

        $chats = $this->createStub(ChatRepository::class);
        $chats->method('moveTo')->willReturnCallback(static function (Chat $chat, ?int $projectId): array {
            $left = $chat->getProjectId();
            $chat->setProjectId($projectId);

            return ['moved' => true, 'left' => $left];
        });

        return new ProjectChatMembership($projects, $access, $chats, $this->createStub(\App\Service\Project\Brief\ProjectBriefDispatcher::class), $this->createStub(ProjectMembers::class));
    }
}
