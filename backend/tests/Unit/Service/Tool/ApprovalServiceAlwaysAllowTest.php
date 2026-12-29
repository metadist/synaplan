<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Tool;

use App\Entity\Approval;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Service\Iam\AuditLogWriter;
use App\Service\Tool\ApprovalArgsRedactor;
use App\Service\Tool\ApprovalRealtimeNotifier;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\ToolsConfig;
use App\Tests\Support\ApprovalArgsFactory;
use App\Tests\Support\ApprovalRowFactory;
use PHPUnit\Framework\TestCase;

/**
 * "Always allow" on an approval a chat run asked for (§0 #187): it is kept
 * under the chat's own key, for write tools only, and never for an MCP tool.
 */
final class ApprovalServiceAlwaysAllowTest extends TestCase
{
    private const OWNER = 7;

    /**
     * @return iterable<string, array{string, string, string, ?string, ?array{string, string}}>
     */
    public static function cases(): iterable
    {
        $run = 'chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

        yield 'a chat run, no key sent' => [$run, 'custom:crm', 'write', null, [ApprovalService::CHAT_RUN_KEY, 'custom:crm']];
        yield 'a chat run, a skill its owner decides on: kept as their choice for the skill, not here' => [$run, 'skill:save_to_folder', 'write', null, null];
        yield 'a chat run, the client names another key' => [$run, 'custom:order', 'write', 'assistant-9', [ApprovalService::CHAT_RUN_KEY, 'custom:order']];
        yield 'a chat run, a tool that deletes' => [$run, 'custom:wipe', 'delete', null, null];
        yield 'a chat run, an MCP tool' => [$run, 'mcp:3:create_issue', 'write', null, null];
        yield 'a chat run, a public link, which asks every time' => [$run, 'skill:share_link', 'write', null, null];
        yield 'a chat run, a mail: the same, kept as the choice for the skill' => [$run, 'skill:email_me', 'write', null, null];
        yield 'not a chat run, no key' => ['ext:inv_1', 'custom:order', 'write', null, null];
        yield 'not a chat run, its own key' => ['ext:inv_1', 'custom:order', 'write', 'assistant-9', ['assistant-9', 'custom:order']];
    }

    /** @param array{string, string}|null $stored */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testWhereTheChoiceIsKept(string $requestedBy, string $tool, string $sideEffect, ?string $sentKey, ?array $stored): void
    {
        $approval = new Approval(self::OWNER, $requestedBy, $tool, $sideEffect, time() + 3600);
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('findOneForOwner')->willReturn($approval);
        $config = $this->createMock(ToolsConfig::class);
        null === $stored
            ? $config->expects(self::never())->method('addAlwaysAllow')
            : $config->expects(self::once())->method('addAlwaysAllow')->with(self::OWNER, $stored[0], $stored[1]);
        $actor = $this->createStub(User::class);
        $actor->method('getId')->willReturn(self::OWNER);

        $service = new ApprovalService($approvals, new ApprovalArgsRedactor(), ApprovalArgsFactory::create(), $config, $this->createStub(ApprovalRealtimeNotifier::class), $this->createStub(AuditLogWriter::class), ApprovalRowFactory::create());
        $service->approve(1, $actor, true, $sentKey);

        self::assertSame(Approval::STATUS_APPROVED, $approval->getStatus());
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function offers(): iterable
    {
        $run = 'chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';

        yield 'an own tool in a chat run: kept for all chats' => [$run, 'custom:crm', 'write', true];
        yield 'code in a chat run' => [$run, 'code_run', 'write', true];
        yield 'an own tool in a saved task: nothing would be kept' => ['task_run:3:n2', 'custom:crm', 'write', false];
        yield 'an own tool a hub client calls: nothing would be kept' => ['hub:4', 'custom:crm', 'write', false];
        yield 'an own tool in a step of a chat answer: nothing would be kept' => ['chat:12', 'custom:crm', 'write', false];
        yield 'a connected tool in a chat run' => [$run, 'mcp:3:create_issue', 'write', true];
        yield 'a connected tool a hub client calls' => ['hub:4', 'mcp:3:create_issue', 'write', true];
        yield 'a connected tool in a saved task: its connection keeps it' => ['task_run:3:n2', 'mcp:3:create_issue', 'write', true];
        yield 'a skill in a saved task: kept as the choice for the skill' => ['task_run:3:n2', 'skill:calendar_event', 'write', true];
        yield 'a tool that deletes' => [$run, 'custom:wipe', 'destructive', false];
        yield 'a public link, which asks every time' => [$run, 'skill:share_link', 'write', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('offers')]
    public function testTheCardOffersItOnlyWhereItIsKept(string $requestedBy, string $tool, string $sideEffect, bool $offered): void
    {
        $approval = new Approval(self::OWNER, $requestedBy, $tool, $sideEffect, time() + 3600);
        $service = new ApprovalService($this->createStub(ApprovalRepository::class), new ApprovalArgsRedactor(), ApprovalArgsFactory::create(), $this->createStub(ToolsConfig::class), $this->createStub(ApprovalRealtimeNotifier::class), $this->createStub(AuditLogWriter::class), ApprovalRowFactory::create());

        self::assertSame($offered, $service->toArray($approval, new User())['canAlwaysAllow']);

        $approval->markApproved(self::OWNER);
        self::assertFalse($service->toArray($approval, new User())['canAlwaysAllow'], 'decided already');
    }

    public function testWithoutTheChoiceNothingIsKept(): void
    {
        $approval = new Approval(self::OWNER, 'chat_run:01JD6Q3Z8Y9X7W6V5T4S3R2Q1P', 'skill:save_to_folder', 'write', time() + 3600);
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('findOneForOwner')->willReturn($approval);
        $config = $this->createMock(ToolsConfig::class);
        $config->expects(self::never())->method('addAlwaysAllow');
        $actor = $this->createStub(User::class);
        $actor->method('getId')->willReturn(self::OWNER);

        (new ApprovalService($approvals, new ApprovalArgsRedactor(), ApprovalArgsFactory::create(), $config, $this->createStub(ApprovalRealtimeNotifier::class), $this->createStub(AuditLogWriter::class), ApprovalRowFactory::create()))->approve(1, $actor);
    }
}
