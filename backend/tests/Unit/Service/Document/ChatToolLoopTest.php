<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Document;

use App\AI\Service\AiFacade;
use App\AI\StructuredOutput\Schema\FileGenerationSchema;
use App\AI\ToolCalling\ToolCallingCapability;
use App\Service\Document\ChatToolLoop;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Document\Tool\DocumentSession;
use App\Service\Document\Tool\DocumentToolRegistry;
use App\Service\Document\Tool\SetCellsTool;
use App\Service\Tool\Exception\ToolNotRegisteredException;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\Execution\ToolInvoker;
use App\Service\Tool\Execution\ToolLimits;
use App\Service\Tool\Execution\ToolOutcome;
use App\Service\Tool\Execution\ToolOutcomeKind;
use App\Service\Tool\Source\DocumentToolSource;
use App\Service\Tool\ToolRegistry;
use App\Service\Tool\ToolsConfig;
use App\Service\Tool\ToolSource;
use App\Service\Tool\ToolSourceInterface;
use App\Tests\Support\DocumentLoopInvoker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ChatToolLoopTest extends TestCase
{
    public function testExecutesToolThenStopsOnPlainReply(): void
    {
        $config = $this->createMock(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn(4);
        $config->method('maxOpsPerTurn')->willReturn(8);

        /** @var AiFacade&MockObject $facade */
        $facade = $this->createMock(AiFacade::class);
        $facade->expects(self::exactly(2))->method('chat')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'call_1',
                    'function' => [
                        'name' => 'set_cells',
                        'arguments' => '{"sheet":"Sheet1","cells":[{"address":"A1","value":"Hi"}]}',
                    ],
                ]],
                'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 1],
            ],
            [
                'content' => 'Updated the sheet.',
                'tool_calls' => [],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2],
            ],
        );

        $tools = new DocumentToolRegistry([new SetCellsTool()]);
        $loop = new ChatToolLoop($facade, $tools, $config, DocumentLoopInvoker::create($tools));
        $session = DocumentSession::empty('xlsx');
        $result = $loop->run([['role' => 'user', 'content' => 'Write Hi']], $session, ['provider' => 'test', 'model' => 'test'], 1);

        self::assertSame('Updated the sheet.', $result->content);
        self::assertTrue($result->finished);
        self::assertTrue($session->hasMutations());
        self::assertSame('Hi', $session->spreadsheet()?->sheet('Sheet1')?->getCell('A1')?->value);
        self::assertSame(5, $result->usage['prompt_tokens']);
    }

    /**
     * Given the file schema next to the tools, a model that can do both mostly
     * answers with the whole file as JSON and changes nothing step by step.
     */
    #[DataProvider('schemaProviders')]
    public function testTheToolsAreNotSentNextToTheFileSchema(string $provider, bool $schemaSent): void
    {
        $config = $this->createStub(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn(2);
        $config->method('maxOpsPerTurn')->willReturn(2);
        $sent = [];
        $facade = $this->createStub(AiFacade::class);
        $facade->method('chat')->willReturnCallback(static function (array $messages, ?int $userId, array $options) use (&$sent): array {
            $sent[] = $options;

            return ['content' => 'Done.', 'tool_calls' => []];
        });
        $tools = new DocumentToolRegistry([new SetCellsTool()]);
        $loop = new ChatToolLoop($facade, $tools, $config, DocumentLoopInvoker::create($tools), toolCalling: new ToolCallingCapability());

        $loop->run([['role' => 'user', 'content' => 'Write Hi']], DocumentSession::empty('xlsx'), ['provider' => $provider, 'structured_output' => FileGenerationSchema::build()], 1);

        self::assertNotEmpty($sent[0]['tools'] ?? []);
        self::assertSame($schemaSent, isset($sent[0]['structured_output']));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function schemaProviders(): iterable
    {
        yield 'a provider that carries both' => ['openrouter', false];
        yield 'a provider that drops the tools for the schema' => ['anthropic', true];
    }

    /**
     * @param int $rounds rounds allowed
     * @param int $steps  tool steps allowed
     */
    #[DataProvider('limits')]
    public function testALoopThatRunsIntoALimitIsNotFinished(int $rounds, int $steps): void
    {
        $config = $this->createStub(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn($rounds);
        $config->method('maxOpsPerTurn')->willReturn($steps);
        $facade = $this->createStub(AiFacade::class);
        $facade->method('chat')->willReturn([
            'content' => '',
            'tool_calls' => [[
                'id' => 'call_1',
                'function' => ['name' => 'set_cells', 'arguments' => '{"sheet":"Sheet1","cells":[{"address":"A1","value":"Hi"}]}'],
            ]],
        ]);
        $tools = new DocumentToolRegistry([new SetCellsTool()]);

        $result = (new ChatToolLoop($facade, $tools, $config, DocumentLoopInvoker::create($tools)))
            ->run([['role' => 'user', 'content' => 'Write Hi']], DocumentSession::empty('xlsx'), [], 1);

        self::assertFalse($result->finished);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function limits(): iterable
    {
        yield 'rounds' => [2, 8];
        yield 'steps' => [8, 1];
    }

    /** Nobody told the model, so its document missed the 17th block and those after it. */
    public function testCallsOverTheCapOfOneTurnAreSentBackToTheModel(): void
    {
        $config = $this->createStub(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn(4);
        $config->method('maxOpsPerTurn')->willReturn(24);
        $calls = [];
        for ($i = 1; $i <= 18; ++$i) {
            $calls[] = ['id' => 'call_'.$i, 'function' => ['name' => 'set_cells', 'arguments' => sprintf('{"sheet":"Sheet1","cells":[{"address":"A%1$d","value":"%1$d"}]}', $i)]];
        }
        $seen = [];
        $facade = $this->createStub(AiFacade::class);
        $facade->method('chat')->willReturnCallback(static function (array $messages) use (&$seen, $calls): array {
            $seen[] = $messages;

            return 1 === count($seen) ? ['content' => '', 'tool_calls' => $calls] : ['content' => 'Done.', 'tool_calls' => []];
        });
        $tools = new DocumentToolRegistry([new SetCellsTool()]);

        (new ChatToolLoop($facade, $tools, $config, DocumentLoopInvoker::create($tools)))
            ->run([['role' => 'user', 'content' => 'Write 18 cells']], DocumentSession::empty('xlsx'), [], 1);

        self::assertCount(18, $seen[1][1]['tool_calls']);
        $answers = array_column(array_slice($seen[1], 2), 'content', 'tool_call_id');
        self::assertCount(18, $answers);
        self::assertSame('Updated 1 cells', $answers['call_16']);
        self::assertSame(ToolLimits::SKIPPED_RESULT, $answers['call_17']);
        self::assertSame(ToolLimits::SKIPPED_RESULT, $answers['call_18']);
    }

    public function testUnknownToolIsReturnedAsErrorNotThrown(): void
    {
        $config = $this->createMock(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn(2);
        $config->method('maxOpsPerTurn')->willReturn(4);

        $facade = $this->createMock(AiFacade::class);
        $facade->method('chat')->willReturnOnConsecutiveCalls(
            [
                'content' => '',
                'tool_calls' => [[
                    'id' => 'call_x',
                    'function' => ['name' => 'not_a_tool', 'arguments' => '{}'],
                ]],
            ],
            ['content' => 'Could not do that.', 'tool_calls' => []],
        );

        $tools = new DocumentToolRegistry([]);
        $loop = new ChatToolLoop($facade, $tools, $config, DocumentLoopInvoker::create($tools));
        $session = DocumentSession::empty('xlsx');
        $result = $loop->run([['role' => 'user', 'content' => 'x']], $session, [], 1);
        self::assertSame('Could not do that.', $result->content);
        self::assertFalse($session->hasMutations());
        self::assertFalse($session->operations[0]->ok);
    }

    public function testUnknownToolThrowsWhenRegistryIsEnabled(): void
    {
        $config = $this->createMock(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn(2);
        $config->method('maxOpsPerTurn')->willReturn(4);

        $facade = $this->createMock(AiFacade::class);
        $facade->method('chat')->willReturn([
            'content' => '',
            'tool_calls' => [[
                'id' => 'call_x',
                'function' => ['name' => 'not_a_tool', 'arguments' => '{}'],
            ]],
        ]);

        $toolsConfig = $this->createMock(ToolsConfig::class);
        $toolsConfig->method('isRegistryEnabled')->willReturn(true);
        $tools = new DocumentToolRegistry([]);
        $loop = new ChatToolLoop(
            $facade,
            $tools,
            $config,
            DocumentLoopInvoker::create($tools),
            new ToolRegistry([]),
            $toolsConfig,
        );
        $this->expectException(ToolNotRegisteredException::class);
        $loop->run([['role' => 'user', 'content' => 'x']], DocumentSession::empty('xlsx'), [], 1);
    }

    /** The gate looks each call up by itself, and tools for one kind of document are not among the others. */
    public function testTheGateHearsWhichKindOfDocumentIsOpen(): void
    {
        $config = $this->createStub(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn(2);
        $config->method('maxOpsPerTurn')->willReturn(8);
        $facade = $this->createStub(AiFacade::class);
        $facade->method('chat')->willReturnOnConsecutiveCalls(
            ['content' => '', 'tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'set_cells', 'arguments' => '{}']]]],
            ['content' => 'Done.', 'tool_calls' => []],
        );
        $invoker = $this->createMock(ToolInvoker::class);
        $invoker->expects(self::once())->method('invoke')
            ->with(self::anything(), self::callback(static fn (ToolInvocation $call): bool => ['documentKind' => 'xlsx'] === $call->registryContext))
            ->willReturn(new ToolOutcome(ToolOutcomeKind::Done, 'ok'));

        (new ChatToolLoop($facade, new DocumentToolRegistry([new SetCellsTool()]), $config, $invoker))
            ->run([['role' => 'user', 'content' => 'Write Hi']], DocumentSession::empty('xlsx'), ['provider' => 'test', 'model' => 'test'], 1);
    }

    /**
     * The loop offers and runs document tools only, so it asks the document
     * source alone. The MCP source would describe the person's connections
     * over the network, also on a widget turn, whose person is the owner.
     */
    public function testOnlyTheDocumentSourceIsAsked(): void
    {
        $config = $this->createStub(DocumentToolsConfig::class);
        $config->method('maxIterations')->willReturn(4);
        $config->method('maxOpsPerTurn')->willReturn(8);

        $offered = [];
        $facade = $this->createMock(AiFacade::class);
        $facade->expects(self::exactly(2))->method('chat')->willReturnCallback(static function (array|string $messages, ?int $userId = null, array $options = []) use (&$offered): array {
            $offered[] = array_map(static fn (array $tool): string => $tool['function']['name'], $options['tools'] ?? []);

            return 1 === count($offered)
                ? ['content' => '', 'tool_calls' => [['id' => 'call_1', 'function' => ['name' => 'set_cells', 'arguments' => '{"sheet":"Sheet1","cells":[{"address":"A1","value":"Hi"}]}']]]]
                : ['content' => 'Updated the sheet.', 'tool_calls' => []];
        });

        $connections = new class implements ToolSourceInterface {
            public int $asked = 0;

            public function source(): ToolSource
            {
                return ToolSource::Mcp;
            }

            public function describe(int $userId, array $context = []): array
            {
                ++$this->asked;

                return [];
            }
        };
        $toolsConfig = $this->createStub(ToolsConfig::class);
        $toolsConfig->method('isRegistryEnabled')->willReturn(true);
        $tools = new DocumentToolRegistry([new SetCellsTool()]);
        $loop = new ChatToolLoop(
            $facade,
            $tools,
            $config,
            DocumentLoopInvoker::create($tools),
            new ToolRegistry([new DocumentToolSource($tools), $connections]),
            $toolsConfig,
        );

        $session = DocumentSession::empty('xlsx');
        $result = $loop->run([['role' => 'user', 'content' => 'Write Hi']], $session, ['provider' => 'test', 'model' => 'test'], 1);

        self::assertSame('Updated the sheet.', $result->content);
        self::assertTrue($session->hasMutations());
        self::assertSame(['set_cells'], $offered[0]);
        self::assertSame(0, $connections->asked);
    }
}
