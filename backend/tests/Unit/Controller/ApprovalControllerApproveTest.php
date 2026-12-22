<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\ApprovalController;
use App\Entity\Approval;
use App\Entity\User;
use App\Message\ResumeApprovalCommand;
use App\Service\AgentTemplate\AgentPublishReview;
use App\Service\Chat\Loop\ChatRunRejectNote;
use App\Service\Email\MailerConfig;
use App\Service\Mcp\Permissions\McpApprovalAllowance;
use App\Service\Mcp\Permissions\McpApprovalConnection;
use App\Service\Tool\ApprovalNotFoundException;
use App\Service\Tool\ApprovalService;
use App\Service\Tool\Policy\SkillSettings;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\UnapprovedTaskRun;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Approving stores the approval as approved first. Whatever happens to
 * "Always allow" after that, the approved action resumes: a second approve
 * would find nothing pending, so nothing else could start it.
 */
final class ApprovalControllerApproveTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->calls = [];
    }

    public function testAlwaysAllowIsKeptBeforeTheRunResumes(): void
    {
        $response = $this->controller()->approve(5, $this->user(), $this->request(['alwaysAllow' => true]));

        self::assertSame(200, $response->getStatusCode());
        // The worker reads the choice when it runs the call, so the choice is stored first.
        self::assertSame(['mcp', 'skill', 'resume'], $this->calls);
    }

    public function testAnApprovedActionResumesWhenKeepingAlwaysAllowFails(): void
    {
        try {
            $this->controller(keeping: new \RuntimeException('database gone'))->approve(5, $this->user(), $this->request(['alwaysAllow' => true]));
            self::fail('The failure is not swallowed.');
        } catch (\RuntimeException $e) {
            self::assertSame('database gone', $e->getMessage());
        }

        self::assertSame(['mcp', 'resume'], $this->calls);
    }

    public function testWithoutAlwaysAllowNothingIsKept(): void
    {
        $this->controller()->approve(5, $this->user(), $this->request([]));

        self::assertSame(['resume'], $this->calls);
    }

    public function testAnApprovalThatIsNotPendingIsNotResumed(): void
    {
        $response = $this->controller(found: false)->approve(5, $this->user(), $this->request(['alwaysAllow' => true]));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], $this->calls);
    }

    private function controller(bool $found = true, ?\Throwable $keeping = null): ApprovalController
    {
        $approval = new Approval(7, 'task_run:3:n2', 'skill:calendar_event', 'write', time() + 3600);
        $approvals = $this->createStub(ApprovalService::class);
        $found
            ? $approvals->method('approve')->willReturn($approval)
            : $approvals->method('approve')->willThrowException(new ApprovalNotFoundException(5));
        $approvals->method('toArray')->willReturn(['tool' => 'skill:calendar_event']);
        $config = $this->createStub(ToolsConfig::class);
        $config->method('isApprovalsEnabled')->willReturn(true);
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->calls[] = $message instanceof ResumeApprovalCommand ? 'resume' : $message::class;

            return new Envelope($message);
        });
        $reviews = $this->createStub(AgentPublishReview::class);
        $reviews->method('isPublishReview')->willReturn(false);
        $mcp = $this->createStub(McpApprovalAllowance::class);
        $mcp->method('grant')->willReturnCallback(function (): bool {
            $this->calls[] = 'mcp';

            return false;
        });
        $connections = $this->createStub(McpApprovalConnection::class);
        $connections->method('decorate')->willReturnArgument(0);
        $skills = $this->createStub(SkillSettings::class);
        $skills->method('decorate')->willReturnArgument(0);
        $skills->method('alwaysAllow')->willReturnCallback(function () use ($keeping): bool {
            if (null !== $keeping) {
                throw $keeping;
            }
            $this->calls[] = 'skill';

            return true;
        });

        $controller = new ApprovalController(
            $approvals,
            $config,
            $bus,
            $this->createStub(MailerConfig::class),
            $reviews,
            $mcp,
            $connections,
            $this->createStub(ChatRunRejectNote::class),
            $skills,
            $this->createStub(UnapprovedTaskRun::class),
        );
        // AbstractController::json() needs the serializer service.
        $container = new Container();
        $container->set('serializer', new class {
            public function serialize(mixed $data, string $format): string
            {
                return json_encode($data, \JSON_THROW_ON_ERROR);
            }
        });
        $controller->setContainer($container);

        return $controller;
    }

    /** @param array<string, mixed> $body */
    private function request(array $body): Request
    {
        return new Request(content: json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);

        return $user;
    }
}
