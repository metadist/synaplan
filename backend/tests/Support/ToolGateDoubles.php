<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolExecutionGate;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;

/**
 * The real gate for unit tests of steps that refuse on their own. Approvals
 * are off and every tool is a known MCP write, so a call goes through; its
 * refusals come from the real `approvals` catalog.
 */
trait ToolGateDoubles
{
    private function openToolGate(): ToolExecutionGate
    {
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturnCallback(
            static fn (int $userId, string $name): ToolDescriptor => new ToolDescriptor($name, $name, '', [], SideEffect::Write, ToolSource::Mcp, $userId),
        );

        return new ToolExecutionGate(
            $this->createStub(ToolsConfig::class),
            $registry,
            $this->createStub(ApprovalPolicy::class),
            $this->createStub(ApprovalService::class),
            ApprovalsTranslator::create(),
        );
    }

    /** One account, found under its own id only. */
    private function accountsSpeaking(string $locale, int $accountId = 7): UserRepository
    {
        $user = $this->createStub(User::class);
        $user->method('getLocale')->willReturn($locale);
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturnCallback(static fn (int $id): ?User => $id === $accountId ? $user : null);

        return $users;
    }
}
