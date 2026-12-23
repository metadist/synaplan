<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Multitask\Execution\Runner;

use App\Entity\CustomTool;
use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Repository\CustomToolRepository;
use App\Repository\McpServerConfigRepository;
use App\Repository\UserRepository;
use App\Service\Mcp\McpClient;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\Runner\ToolCallRunner;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\SavedTask\Graph\StepInputResolver;
use App\Service\Tool\Custom\HttpToolExecutor;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Tests\Support\ToolGateDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ToolCallRunnerTest extends TestCase
{
    use ToolGateDoubles;

    public function testUnregisteredToolFailsClearly(): void
    {
        $registry = $this->createMock(ToolRegistry::class);
        $registry->method('get')->willReturn(null);
        $runner = new ToolCallRunner(
            $registry,
            new StepInputResolver(),
            $this->createMock(HttpToolExecutor::class),
            $this->createMock(CustomToolRepository::class),
            $this->createMock(McpClient::class),
            $this->createMock(McpServerConfigRepository::class),
            $this->createMock(UserRepository::class),
            new NullLogger(),
        );
        $message = new Message();
        $message->setUserId(4);
        $result = $runner->run(
            new TaskNode('t1', Capability::ToolCall, [], [], ['tool' => 'custom:gone']),
            new NodeContext($message, [], 4, ['language' => 'en']),
        );

        self::assertFalse($result->isSuccessful());
        self::assertNotNull($result->error);
        self::assertStringContainsString('gone', $result->error);
    }

    public function testPlannerNoteListsCustomToolsAndStaysHiddenWithoutAny(): void
    {
        $empty = $this->runner($this->createMock(ToolRegistry::class));
        self::assertTrue($empty->describe()[0]->requiresDynamicNote);
        self::assertNull(($empty->describe()[0]->dynamicNote)(4, []));

        $registry = $this->createMock(ToolRegistry::class);
        $registry->method('forUser')->willReturn([
            new ToolDescriptor(
                'custom:walk_ticket_create',
                'Create a ticket',
                '',
                [],
                SideEffect::Write,
                ToolSource::Custom,
                4,
            ),
        ]);
        $note = ($this->runner($registry)->describe()[0]->dynamicNote)(4, []);
        self::assertNotNull($note);
        self::assertStringContainsString('custom:walk_ticket_create', $note);
        self::assertStringNotContainsString('MCP', $note);
    }

    public function testPlannerNoteHidesCustomToolsWhenRegistryIsDisabled(): void
    {
        $registry = $this->createMock(ToolRegistry::class);
        $registry->expects(self::never())->method('forUser');
        $toolsConfig = $this->createMock(ToolsConfig::class);
        $toolsConfig->method('isRegistryEnabled')->willReturn(false);
        $toolsConfig->method('isCustomHttpEnabled')->willReturn(true);

        $note = ($this->runner($registry, $toolsConfig)->describe()[0]->dynamicNote)(4, []);
        self::assertNull($note);
    }

    public function testCustomRunFailsWhenRegistryIsDisabled(): void
    {
        $registry = $this->createMock(ToolRegistry::class);
        $registry->method('get')->willReturn(new ToolDescriptor(
            'custom:walk_ticket_create',
            'Create a ticket',
            '',
            [],
            SideEffect::Write,
            ToolSource::Custom,
            4,
            meta: ['toolId' => 9],
        ));
        $toolsConfig = $this->createMock(ToolsConfig::class);
        $toolsConfig->method('isRegistryEnabled')->willReturn(false);
        $toolsConfig->method('isCustomHttpEnabled')->willReturn(true);

        $message = new Message();
        $message->setUserId(4);
        $result = $this->runner($registry, $toolsConfig)->run(
            new TaskNode('t1', Capability::ToolCall, [], [], ['tool' => 'custom:walk_ticket_create']),
            new NodeContext($message, [], 4, ['language' => 'en']),
        );

        self::assertFalse($result->isSuccessful());
        self::assertSame('Custom tools are turned off', $result->error);
    }

    /** No account means no account language: the run's own one is the closest. */
    public function testAStepWithoutAnAccountIsRefusedInTheRunsLanguage(): void
    {
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn(new ToolDescriptor('mcp:3:lookup', 'lookup', '', [], SideEffect::Read, ToolSource::Mcp, 4));
        $users = $this->createStub(UserRepository::class);
        $users->method('find')->willReturn(null);
        $runner = new ToolCallRunner(
            $registry,
            new StepInputResolver(),
            $this->createStub(HttpToolExecutor::class),
            $this->createStub(CustomToolRepository::class),
            $this->createStub(McpClient::class),
            $this->createStub(McpServerConfigRepository::class),
            $users,
            new NullLogger(),
            $this->openToolGate(),
        );
        $refusal = static fn (array $classification): ?string => $runner->run(
            new TaskNode('t1', Capability::ToolCall, [], [], ['tool' => 'mcp:3:lookup']),
            new NodeContext((new Message())->setUserId(4), [], 4, $classification),
        )->error;

        self::assertSame('Dieses Konto kann keine gespeicherten Aufgaben ausführen', $refusal(['language' => 'de']));
        self::assertSame('This account cannot run Saved Tasks', $refusal([]));
    }

    #[DataProvider('toolTitles')]
    public function testAnErrorAnswerFailsTheStepInTheAccountLanguageOfItsOwner(string $title, string $shown): void
    {
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn(new ToolDescriptor('custom:ticket', $title, '', [], SideEffect::Read, ToolSource::Custom, 4, meta: ['toolId' => 9]));
        $tools = $this->createStub(CustomToolRepository::class);
        $tools->method('find')->willReturn(new CustomTool(4, 'ticket', $title));
        $http = $this->createStub(HttpToolExecutor::class);
        $http->method('execute')->willReturn(['status' => 404, 'summary' => 'Request finished', 'fields' => [], 'truncated' => false, 'body' => '']);
        $runner = new ToolCallRunner(
            $registry,
            new StepInputResolver(),
            $http,
            $tools,
            $this->createStub(McpClient::class),
            $this->createStub(McpServerConfigRepository::class),
            $this->accountsSpeaking('de', 4),
            new NullLogger(),
            $this->openToolGate(),
        );
        $result = $runner->run(
            new TaskNode('t1', Capability::ToolCall, [], [], ['tool' => 'custom:ticket']),
            new NodeContext((new Message())->setUserId(4), [], 4, ['language' => 'en']),
        );

        self::assertTrue($result->isExplainedFailure());
        self::assertSame(sprintf('Das andere System hat die Anfrage von „%s“ nicht angenommen.', $shown), $result->error);
        self::assertNull($result->text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function toolTitles(): iterable
    {
        yield 'title' => ['Create a ticket', 'Create a ticket'];
        yield 'no title' => ['', 'custom:ticket'];
    }

    public function testAnMcpStepKeepsTextLongerThanTheModelClamp(): void
    {
        $long = str_repeat('B', 13000);
        $registry = $this->createStub(ToolRegistry::class);
        $registry->method('get')->willReturn(new ToolDescriptor(
            'mcp:3:lookup',
            'lookup',
            '',
            [],
            SideEffect::Read,
            ToolSource::Mcp,
            4,
            meta: ['serverId' => 3, 'tool' => 'lookup'],
        ));
        $server = new McpServerConfig();
        $server->setUserId(4)->setName('crm')->setUrl('https://8.8.8.8/mcp')->setEnabled(true);
        $servers = $this->createStub(McpServerConfigRepository::class);
        $servers->method('findByIdAndUser')->willReturn($server);
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturn([
            'content' => [['type' => 'text', 'text' => $long]],
            'isError' => false,
        ]);
        $runner = new ToolCallRunner(
            $registry,
            new StepInputResolver(),
            $this->createStub(HttpToolExecutor::class),
            $this->createStub(CustomToolRepository::class),
            $client,
            $servers,
            $this->createStub(UserRepository::class),
            new NullLogger(),
        );
        $message = new Message();
        $message->setUserId(4);
        $result = $runner->run(
            new TaskNode('t1', Capability::ToolCall, [], [], ['tool' => 'mcp:3:lookup']),
            new NodeContext($message, [], 4, ['language' => 'en']),
        );

        self::assertTrue($result->isSuccessful());
        self::assertSame($long, $result->text);
        self::assertSame($long, $result->metadata['summary']);
    }

    private function runner(ToolRegistry $registry, ?ToolsConfig $toolsConfig = null): ToolCallRunner
    {
        return new ToolCallRunner(
            $registry,
            new StepInputResolver(),
            $this->createMock(HttpToolExecutor::class),
            $this->createMock(CustomToolRepository::class),
            $this->createMock(McpClient::class),
            $this->createMock(McpServerConfigRepository::class),
            $this->createMock(UserRepository::class),
            new NullLogger(),
            toolsConfig: $toolsConfig,
        );
    }
}
