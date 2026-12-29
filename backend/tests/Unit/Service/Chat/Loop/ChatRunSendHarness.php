<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Chat\Loop;

use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\File;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\ChatFileRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Chat\Loop\ChatRunScope;
use App\Service\Chat\Loop\ChatRunSendGate;
use App\Service\Chat\Loop\ChatRunState;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ApprovalArgsFactory;
use Symfony\Component\Clock\MockClock;

/**
 * The person, chat, files and approval gate every send test of a run uses.
 */
trait ChatRunSendHarness
{
    private const RUN_ID = '01JD6Q3Z8Y9X7W6V5T4S3R2Q1P';
    private const USER = 7;
    private const CHAT = 11;

    private function gate(string $tool, ?ToolInvoker $invoker = null, ?ApprovalRepository $approvals = null, bool $registered = true, ?ToolExecutionGate $executionGate = null): ChatRunSendGate
    {
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn($registered ? new ToolDescriptor($tool, $tool, 'x', ['type' => 'object'], SideEffect::Write, ToolSource::Skill, self::USER) : null);

        return new ChatRunSendGate(
            $registry,
            $invoker ?? $this->allowing(),
            new ChatRunApprovals($approvals ?? $this->createStub(ApprovalRepository::class), new MockClock('2026-12-11 09:00:00'), ApprovalArgsFactory::create()),
            null,
            $executionGate,
        );
    }

    private function allowing(): ToolInvoker
    {
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::Done, ''));

        return $invoker;
    }

    private function waiting(int $approvalId = 91): ToolInvoker
    {
        $invoker = $this->createStub(ToolInvoker::class);
        $invoker->method('invoke')->willReturn(new ToolOutcome(ToolOutcomeKind::NeedsApproval, '', $approvalId));

        return $invoker;
    }

    /** @param array<string, mixed> $args */
    private function approved(string $tool, array $args): ApprovalRepository
    {
        $approval = new Approval(self::USER, 'chat_run:'.self::RUN_ID, $tool, 'write', time() + 3600);
        $approval->setArgs($args);
        $approval->markApproved(self::USER);
        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('find')->willReturn($approval);

        return $approvals;
    }

    /** Files 55 and 56 are in the chat and the person's own; 58 is in the chat but someone else's. */
    private function chatFiles(): ChatFileRepository
    {
        $files = $this->createStub(ChatFileRepository::class);
        $files->method('findInChat')->willReturnCallback(fn (int $userId, int $chatId, ?string $groupKey, int $id): ?File => self::USER === $userId && self::CHAT === $chatId && \in_array($id, [55, 56, 58], true)
            ? $this->file($id)
            : null);

        return $files;
    }

    private function file(int $id): File
    {
        $file = $this->createStub(File::class);
        $file->method('getId')->willReturn($id);
        $file->method('getUserId')->willReturn(58 === $id ? 8 : self::USER);
        $file->method('getFileName')->willReturn(55 === $id ? 'Concept.docx' : 'Other.pdf');
        $file->method('getFilePath')->willReturn(55 === $id ? 'concept.docx' : 'other.pdf');

        return $file;
    }

    private function scope(?User $user = null): ChatRunScope
    {
        if (null === $user) {
            $user = $this->createStub(User::class);
            $user->method('getId')->willReturn(self::USER);
        }
        $chat = $this->createStub(Chat::class);
        $chat->method('getId')->willReturn(self::CHAT);

        return new ChatRunScope($user, $chat, null);
    }

    private function state(string $locale = 'en'): ChatRunState
    {
        return new ChatRunState(self::RUN_ID, self::USER, self::CHAT, 400, null, null, $locale, '', [], 1);
    }
}
