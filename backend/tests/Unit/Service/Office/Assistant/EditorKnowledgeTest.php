<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Office\Assistant;

use App\AI\Messages\Mcp\McpToolCatalogAdapter;
use App\AI\Messages\Tools\KnowledgeSearchTool;
use App\AI\Messages\Tools\WebSearchTool;
use App\AI\OpenAI\OpenAiGatewayToolCatalog;
use App\Entity\ApiKey;
use App\Entity\Model;
use App\Entity\User;
use App\Service\Api\OpenAiChatCaller;
use App\Service\Api\OpenAiChatCompletionRequest;
use App\Service\Api\OpenAiChatProviderOptions;
use App\Service\Api\OpenAiToolCallingGate;
use App\Service\Document\DocumentToolsConfig;
use App\Service\Mcp\McpClientConfig;
use App\Service\Memory\UserMemoryService;
use App\Service\MessagesGateway\MessagesGatewayConfig;
use App\Service\Office\Assistant\EditorKnowledge;
use App\Service\Tool\Execution\BuiltinToolExecutor;
use App\Service\Tool\Execution\ToolCaller;
use App\Service\Tool\Execution\ToolChannel;
use App\Service\Tool\Execution\ToolInvocation;
use App\Service\Tool\SideEffect;
use App\Service\Tool\ToolDescriptor;
use App\Service\Tool\ToolSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** The AI in the editor searches the person's library and memories, where the administrator allows it. */
final class EditorKnowledgeTest extends TestCase
{
    private const EDITOR = ['office:assistant'];

    private bool $switchedOn = true;
    private bool $keepsMemories = true;
    /** @var list<array<string, mixed>> */
    private array $remembered = [['key' => 'company', 'value' => 'Marlene Boats']];
    /** @var array{text: string, isError: bool, summary: string} */
    private array $files = ['text' => 'file: terms.pdf', 'isError' => false, 'summary' => 'terms'];

    /**
     * @param list<string>         $scopes
     * @param array<string, mixed> $body
     * @param list<string>         $expected
     */
    #[DataProvider('requests')]
    public function testOnlyTheKeyOfTheEditorGetsTheSearch(array $scopes, array $body, bool $switchedOn, array $expected): void
    {
        $this->switchedOn = $switchedOn;
        $parsed = OpenAiChatCompletionRequest::fromBody($body + ['messages' => [['role' => 'user', 'content' => 'Add our terms']]]);
        $request = Request::create('/v1/chat/completions', 'POST', server: ['HTTP_USER_AGENT' => 'COOLWSD HTTP Agent 26.04.7.1']);
        $request->attributes->set('api_key', (new ApiKey())->setScopes($scopes));
        $gate = $this->createStub(OpenAiToolCallingGate::class);
        $gate->method('allows')->willReturn(true);
        $options = new OpenAiChatProviderOptions($gate, 'test-secret', editorKnowledge: $this->knowledge());

        self::assertSame($expected, $options->serverTools($this->user(), $parsed, OpenAiChatCaller::of($request, $parsed->messages), $this->createStub(Model::class)));
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, bool, list<string>}> */
    public static function requests(): iterable
    {
        $tools = ['tools' => [['type' => 'function', 'function' => ['name' => 'transform_document_structure']]]];

        yield 'the editor' => [self::EDITOR, $tools, true, ['editor_knowledge']];
        yield 'switched off' => [self::EDITOR, $tools, false, []];
        yield 'the editor wants an answer without tools' => [self::EDITOR, $tools + ['tool_choice' => 'none'], true, []];
        yield 'the editor declares no tools' => [self::EDITOR, [], true, []];
        yield 'another key that names itself as the editor' => [['*'], $tools, true, []];
        yield 'a client that asks for a tool itself' => [['*'], $tools + ['synaplan_tools' => ['web_search']], true, ['web_search']];
    }

    public function testTheModelIsToldAboutMemoriesOnlyWhereThereAreSome(): void
    {
        self::assertStringContainsString('facts they told the assistant', $this->knowledge()->declaration($this->user())['description']);

        $this->keepsMemories = false;
        self::assertStringNotContainsString('facts they told the assistant', $this->knowledge()->declaration($this->user())['description']);
    }

    public function testTheGatewayDeclaresItAndLeavesTheNameToTheClient(): void
    {
        $catalog = new OpenAiGatewayToolCatalog($this->createStub(McpToolCatalogAdapter::class), $this->createStub(McpClientConfig::class), $this->createStub(WebSearchTool::class), $this->createStub(MessagesGatewayConfig::class), editorKnowledge: $this->knowledge());
        $own = ['type' => 'function', 'function' => ['name' => KnowledgeSearchTool::NAME]];

        self::assertSame([KnowledgeSearchTool::NAME], array_keys($catalog->build($this->user(), [], [OpenAiGatewayToolCatalog::EDITOR_KNOWLEDGE])['dispatch']));
        self::assertSame([], $catalog->build($this->user(), [$own], [OpenAiGatewayToolCatalog::EDITOR_KNOWLEDGE])['dispatch']);
        self::assertSame([], $catalog->build($this->user(), [], OpenAiGatewayToolCatalog::SERVER_TOOLS)['dispatch']);
    }

    public function testItAnswersWithMemoriesAndFiles(): void
    {
        self::assertSame("What Synaplan remembers about the person:\n- company: Marlene Boats\n\nTheir files:\nfile: terms.pdf", $this->outcome()->text);
    }

    public function testAPersonWhoKeepsNoMemoriesGetsFilesOnly(): void
    {
        $this->keepsMemories = false;

        self::assertSame('file: terms.pdf', $this->outcome()->text);
    }

    public function testAQuestionWithoutAQueryStaysAnError(): void
    {
        $this->files = ['text' => 'knowledge_search requires a query.', 'isError' => true, 'summary' => ''];

        self::assertTrue($this->outcome()->isError);
    }

    private function outcome(): \App\Service\Tool\Execution\ToolExecution
    {
        $tool = new ToolDescriptor(KnowledgeSearchTool::NAME, 'Search', '', [], SideEffect::Read, ToolSource::Builtin, 0);

        return (new BuiltinToolExecutor(editorKnowledge: $this->knowledge()))->execute($tool, new ToolInvocation(
            KnowledgeSearchTool::NAME,
            ['query' => 'terms'],
            new ToolCaller(4, ToolChannel::OPENAI),
            user: $this->user(),
        ));
    }

    private function knowledge(): EditorKnowledge
    {
        $switches = $this->createStub(DocumentToolsConfig::class);
        $switches->method('isEditorKnowledgeEnabled')->willReturn($this->switchedOn);
        $library = $this->createStub(KnowledgeSearchTool::class);
        $library->method('declaration')->willReturn(['name' => KnowledgeSearchTool::NAME, 'description' => '', 'input_schema' => ['type' => 'object']]);
        $library->method('executeInLibrary')->willReturn($this->files);
        $memories = $this->createStub(UserMemoryService::class);
        $memories->method('isAvailable')->willReturn(true);
        $memories->method('searchMemories')->willReturn($this->remembered);

        return new EditorKnowledge($switches, $library, $memories);
    }

    private function user(): User
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(4);
        $user->method('isMemoriesEnabled')->willReturn($this->keepsMemories);

        return $user;
    }
}
