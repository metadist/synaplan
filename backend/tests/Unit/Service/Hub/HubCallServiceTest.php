<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Hub;

use App\Entity\Approval;
use App\Entity\AuditLogEntry;
use App\Entity\User;
use App\Repository\ApprovalRepository;
use App\Repository\AuditLogEntryRepository;
use App\Service\Hub\HubAccess;
use App\Service\Hub\HubApprovals;
use App\Service\Hub\HubCallResult;
use App\Service\Hub\HubCallService;
use App\Service\Hub\HubCatalog;
use App\Service\Hub\HubSharing;
use App\Service\Iam\AuditLogWriter;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolExecution;
use App\Service\Tool\Execution\ToolExecutorInterface;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Policy\ApprovalPolicy;
use App\Service\Tool\Policy\DefinitionAssistantPolicyProvider;
use App\Service\Tool\Policy\McpToolMeta;
use App\Service\Tool\Policy\NullGroupPolicyProvider;
use App\Service\Tool\SideEffect;
use App\Service\Tool\Source\McpClientToolSource;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Service\Tool\ToolSourceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class HubCallServiceTest extends TestCase
{
    use ConfigRowsTrait;

    private const SECRET = 'test-secret';

    private const ARGUMENTS = ['query' => 'invoice 2026', 'filters' => ['year' => 2026, 'type' => 'pdf']];

    /** @var list<ToolInvocation> */
    private array $runs = [];

    /** @var list<AuditLogEntry> */
    private array $audit = [];

    private ?Approval $latest = null;

    private bool $claimed = true;

    /** @var list<Approval> */
    private array $saved = [];

    private int $described = 0;

    private bool $lockHeld = false;

    /** @var list<bool> */
    private array $heldWhileRunning = [];

    private ToolExecution $answer;

    protected function setUp(): void
    {
        $this->answer = new ToolExecution('Found 2 invoices', false, 'mcp', 'read', details: [
            'content' => [['type' => 'text', 'text' => 'Found 2 invoices']],
            'structured' => ['hits' => 2],
            'toolError' => false,
            'ref' => 'mcp:95:search',
        ]);
    }

    public function testACallRunsAsThePersonThroughTheHubChannelAndIsAudited(): void
    {
        $result = $this->service()->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);

        self::assertSame(HubCallResult::DONE, $result->status);
        self::assertSame([['type' => 'text', 'text' => 'Found 2 invoices']], $result->content);
        self::assertSame(['hits' => 2], $result->structured);
        self::assertFalse($result->isError);
        self::assertCount(1, $this->runs);
        $run = $this->runs[0];
        self::assertSame('mcp:95:search', $run->toolName);
        self::assertSame(self::ARGUMENTS, $run->arguments, 'the client\'s own arguments');
        self::assertSame(ToolChannel::HUB, $run->caller->channel);
        self::assertSame([McpClientToolSource::CONTEXT_SERVER_IDS => [95]], $run->registryContext, 'the gate looks the tool up among its own connection\'s tools');
        self::assertTrue($run->recordUsage);
        self::assertNotNull($run->decision);
        self::assertFalse($run->decision->alreadyApproved);
        self::assertStringStartsWith(HubApprovals::REQUESTER_PREFIX, $run->decision->requestedBy);
        self::assertCount(1, $this->audit);
        self::assertSame(HubCallService::AUDIT_ACTION, $this->audit[0]->getAction());
        self::assertSame(['service' => 'mcp:95', 'via' => 'api', 'client' => 'api_key:12', 'status' => 'done', 'isError' => false, 'approvalId' => null], $this->audit[0]->getSubject());
    }

    public function testAnAnswerWithAnErrorStillRanAndAnUnreachableServiceFailed(): void
    {
        $this->answer = new ToolExecution('MCP tool search reported an error: no such project', true, 'mcp', 'read', details: ['content' => [['type' => 'text', 'text' => 'no such project']], 'toolError' => true]);
        $answered = $this->service()->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);
        self::assertSame([HubCallResult::DONE, true, 200], [$answered->status, $answered->isError, $answered->httpStatus()]);

        $this->answer = new ToolExecution('MCP request failed: timeout', true, 'mcp', 'read', details: ['transport' => true, 'httpStatus' => null, 'content' => []]);
        $failed = $this->service()->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);
        self::assertSame([HubCallResult::FAILED, 502], [$failed->status, $failed->httpStatus()]);
    }

    public function testOnlyACatalogToolRunsAndTooLargeArgumentsDoNot(): void
    {
        $service = $this->service();

        self::assertSame(HubCallResult::NOT_FOUND, $service->call($this->user(), $this->access(), 'mcp:95:search', [])->status);
        self::assertSame(HubCallResult::NOT_FOUND, $service->call($this->user(), new HubAccess(true, false, HubAccess::VIA_API, 'api_key:12'), 'mcp__95__create_issue', [])->status);
        self::assertSame(HubCallResult::INVALID, $service->call($this->user(), $this->access(), 'mcp__95__search', ['text' => str_repeat('x', 70000)])->status);
        self::assertSame([], $this->runs);
        self::assertSame([], $this->audit, 'nothing ran, nothing to audit');
    }

    public function testThePersonIsAskedOnceAndARejectionStands(): void
    {
        $this->latest = $this->approval(Approval::STATUS_PENDING);
        $waiting = $this->service()->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);

        self::assertSame([HubCallResult::APPROVAL_REQUIRED, 202], [$waiting->status, $waiting->httpStatus()]);
        self::assertSame(41, $waiting->approval?->getId());
        self::assertStringContainsString('approval #41', $waiting->text);

        $this->latest = $this->approval(Approval::STATUS_REJECTED);
        $rejected = $this->service()->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);
        self::assertSame([HubCallResult::REJECTED, 403], [$rejected->status, $rejected->httpStatus()]);
        self::assertSame([], $this->runs, 'neither asks the service');
    }

    public function testAnApprovedCallRunsOnceWithTheClientsArguments(): void
    {
        $this->latest = $this->approval(Approval::STATUS_APPROVED);

        $result = $this->service()->call($this->user(), $this->access(), 'mcp__95__search', ['filters' => ['type' => 'pdf', 'year' => 2026], 'query' => 'invoice 2026']);

        self::assertSame(HubCallResult::DONE, $result->status);
        self::assertTrue($this->runs[0]->decision?->alreadyApproved);
        self::assertSame(41, $this->runs[0]->caller->approvalId);
        self::assertSame(Approval::STATUS_EXECUTED, $this->latest->getStatus());
        self::assertSame('mcp:95:search', $this->latest->getResultRef());
        self::assertSame([$this->latest], $this->saved);
    }

    public function testAnApprovalAnotherCallTookIsNotUsedAgain(): void
    {
        $this->latest = $this->approval(Approval::STATUS_APPROVED);
        $this->claimed = false;

        $this->service()->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);

        self::assertFalse($this->runs[0]->decision?->alreadyApproved, 'the gate decides again');
        self::assertNull($this->runs[0]->caller->approvalId);
        self::assertSame([], $this->saved);
    }

    public function testTheLimitPerPersonHolds(): void
    {
        $service = $this->service(limit: 2);
        $service->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);
        $service->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);
        $limited = $service->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);

        self::assertSame([HubCallResult::RATE_LIMITED, 429], [$limited->status, $limited->httpStatus()]);
        self::assertGreaterThan(0, $limited->retryAfter);
        self::assertCount(2, $this->runs);
    }

    public function testIdenticalCallsTakeTurnsAndAnApprovedOneRunsOutsideTheTurn(): void
    {
        $resources = [];
        $lock = $this->createStub(SharedLockInterface::class);
        $lock->method('acquire')->willReturnCallback(function (): bool {
            $this->lockHeld = true;

            return true;
        });
        $lock->method('release')->willReturnCallback(function (): void {
            $this->lockHeld = false;
        });
        $locks = $this->createStub(LockFactory::class);
        $locks->method('createLock')->willReturnCallback(static function (string $resource) use (&$resources, $lock): SharedLockInterface {
            $resources[] = $resource;

            return $lock;
        });

        $this->service(locks: $locks)->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);
        $this->latest = $this->approval(Approval::STATUS_APPROVED);
        $this->service(locks: $locks)->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);

        $turn = 'hub-call:7:'.$this->requester();
        self::assertSame([$turn, $turn], $resources, 'one turn per person, tool and arguments');
        self::assertSame([true, false], $this->heldWhileRunning, 'a call that may ask runs in its turn; an approved one after it');
        self::assertFalse($this->lockHeld);
    }

    public function testALimitedClientIsRefusedBeforeAnyServiceIsAsked(): void
    {
        $service = $this->service(limit: 1);
        $service->call($this->user(), $this->access(), 'mcp__95__no_such_tool', []);
        $described = $this->described;
        self::assertGreaterThan(0, $described);

        $limited = $service->call($this->user(), $this->access(), 'mcp__95__search', self::ARGUMENTS);

        self::assertSame(HubCallResult::RATE_LIMITED, $limited->status);
        self::assertSame($described, $this->described, 'the catalog was not built again');
        self::assertSame([], $this->runs);
    }

    private function service(int $limit = 100, ?LockFactory $locks = null): HubCallService
    {
        $this->configRows = ['0|TOOLS|APPROVALS_ENABLED' => '1', '7|HUB|mcp:95' => 'all'];
        $config = $this->configOverRows();
        $tools = new ToolsConfig($config);
        $catalog = new HubCatalog(new ToolRegistry([$this->source()]), new HubSharing($config), $tools, new ApprovalPolicy($tools, new NullGroupPolicyProvider(), new DefinitionAssistantPolicyProvider()), new NullLogger());

        $approvals = $this->createStub(ApprovalRepository::class);
        $approvals->method('findLatestForOwnerRequest')->willReturnCallback(fn (): ?Approval => $this->latest);
        $approvals->method('claimApproved')->willReturnCallback(fn (): bool => $this->claimed);
        $approvals->method('save')->willReturnCallback(function (Approval $approval): void {
            $this->saved[] = $approval;
        });
        $entries = $this->createStub(AuditLogEntryRepository::class);
        $entries->method('save')->willReturnCallback(function (AuditLogEntry $entry): void {
            $this->audit[] = $entry;
        });

        return new HubCallService(
            $catalog,
            new HubApprovals($approvals, self::SECRET),
            new ToolInvoker([$this->executor()]),
            new RateLimiterFactory(['id' => 'hub_calls', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 minute'], new InMemoryStorage()),
            $locks ?? new LockFactory(new InMemoryStore()),
            new AuditLogWriter($entries),
            new NullLogger(),
        );
    }

    private function executor(): ToolExecutorInterface
    {
        return new class($this) implements ToolExecutorInterface {
            public function __construct(private readonly HubCallServiceTest $test)
            {
            }

            public function supports(ToolDescriptor $tool): bool
            {
                return true;
            }

            public function execute(ToolDescriptor $tool, ToolInvocation $invocation): ToolExecution
            {
                return $this->test->ran($invocation);
            }
        };
    }

    /**
     * @internal called by the fake executor
     */
    public function ran(ToolInvocation $invocation): ToolExecution
    {
        $this->runs[] = $invocation;
        $this->heldWhileRunning[] = $this->lockHeld;

        return $this->answer;
    }

    /**
     * @internal called by the fake source
     */
    public function described(): void
    {
        ++$this->described;
    }

    private function source(): ToolSourceInterface
    {
        return new readonly class($this) implements ToolSourceInterface {
            public function __construct(private HubCallServiceTest $test)
            {
            }

            public function source(): ToolSource
            {
                return ToolSource::Mcp;
            }

            public function describe(int $userId, array $context = []): array
            {
                $this->test->described();
                $tool = static fn (string $name, SideEffect $class): ToolDescriptor => new ToolDescriptor('mcp:95:'.$name, $name, '', ['type' => 'object'], $class, ToolSource::Mcp, $userId, meta: [
                    'serverId' => 95, 'serverName' => 'Drive', 'tool' => $name, McpToolMeta::CONNECTION_OUTCOME => 'auto', 'gatewayName' => 'mcp__95__'.$name, 'annotations' => [],
                ]);

                return [$tool('search', SideEffect::Read), $tool('create_issue', SideEffect::Write)];
            }
        };
    }

    private function requester(): string
    {
        return (new HubApprovals($this->createStub(ApprovalRepository::class), self::SECRET))->requesterFor('mcp:95:search', self::ARGUMENTS);
    }

    private function approval(string $status): Approval
    {
        $approval = new Approval(7, $this->requester(), 'mcp:95:search', 'read', time() + 3600);
        (new \ReflectionProperty($approval, 'id'))->setValue($approval, 41);
        if (Approval::STATUS_APPROVED === $status) {
            $approval->markApproved(7);
        } elseif (Approval::STATUS_REJECTED === $status) {
            $approval->markRejected(7);
        }

        return $approval;
    }

    private function access(): HubAccess
    {
        return new HubAccess(true, true, HubAccess::VIA_API, 'api_key:12');
    }

    private function user(): User
    {
        $user = new User();
        (new \ReflectionProperty($user, 'id'))->setValue($user, 7);

        return $user;
    }
}
