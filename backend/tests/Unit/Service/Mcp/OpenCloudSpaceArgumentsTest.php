<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Mcp;

use App\Entity\McpServerConfig;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientException;
use App\Service\Mcp\McpToolRegistry;
use App\Service\Mcp\OpenCloudSpaceArguments;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class OpenCloudSpaceArgumentsTest extends TestCase
{
    private const PERSONAL_ID = '248470d9-f768-4bc5-ad7e-53a00b62db98$92289e30-c76c-4438-9a9c-fd7c47d157f0';

    public function testAMissingSpaceIsThePersonalSpace(): void
    {
        $arguments = $this->completer()->complete($this->server(), $this->tool('list_folder'), [], 'What is in my OpenCloud home folder?');

        self::assertSame(['space' => 'Test User'], $arguments);
    }

    public function testASpaceNameInOtherCaseGetsItsExactName(): void
    {
        $arguments = $this->completer()->complete($this->server(), $this->tool('read_file'), ['space' => 'test user', 'path' => 'a.md'], '');

        self::assertSame(['space' => 'Test User', 'path' => 'a.md'], $arguments);
    }

    public function testAFolderWrittenAsTheSpaceGoesInFrontOfThePath(): void
    {
        $arguments = $this->completer()->complete(
            $this->server(),
            $this->tool('read_file'),
            ['space' => 'Projects', 'path' => 'Apollo/budget-2026.csv'],
            'What is the total amount in my budget?',
        );

        self::assertSame(['space' => 'Test User', 'path' => 'Projects/Apollo/budget-2026.csv'], $arguments);
    }

    public function testTheLongerPathTheMessageNamesWins(): void
    {
        $arguments = $this->completer()->complete(
            $this->server(),
            $this->tool('read_file'),
            ['space' => 'Apollo', 'path' => 'budget-2026.csv'],
            'What is the total amount in Projects/Apollo/budget-2026.csv in my OpenCloud?',
        );

        self::assertSame(['space' => 'Test User', 'path' => 'Projects/Apollo/budget-2026.csv'], $arguments);
    }

    public function testAnIdAndAnOptionalMissingSpacePassWithoutAList(): void
    {
        $client = $this->createMock(McpClient::class);
        $client->expects(self::never())->method('callTool');
        $completer = new OpenCloudSpaceArguments($client, $this->registry(), new NullLogger());

        self::assertSame(['space' => self::PERSONAL_ID], $completer->complete($this->server(), $this->tool('list_folder'), ['space' => self::PERSONAL_ID], ''));
        self::assertSame(['query' => 'travel'], $completer->complete($this->server(), $this->tool('search'), ['query' => 'travel'], ''));
    }

    public function testAnOptionalSpaceNoSpaceHasIsLeftOut(): void
    {
        $arguments = $this->completer()->complete($this->server(), $this->tool('search'), ['space' => 'Apollo', 'query' => 'notes'], '');

        self::assertSame(['query' => 'notes'], $arguments);
    }

    public function testAServerWithoutSpacesIsLeftAlone(): void
    {
        $client = $this->createMock(McpClient::class);
        $client->expects(self::never())->method('callTool');
        $registry = $this->createStub(McpToolRegistry::class);
        $registry->method('toolsFor')->willReturn([$this->tool('read_file')]);

        $arguments = (new OpenCloudSpaceArguments($client, $registry, new NullLogger()))
            ->complete($this->server(), $this->tool('read_file'), ['space' => 'Projects', 'path' => 'a.md'], '');

        self::assertSame(['space' => 'Projects', 'path' => 'a.md'], $arguments);
    }

    public function testNoLookupWithoutAnAutoReadOnlyListSpaces(): void
    {
        $approve = $this->server('{"tools":{"list_spaces":"approve"}}');
        $unannotated = array_map(
            static fn (array $tool): array => 'list_spaces' === $tool['name'] ? ['annotations' => []] + $tool : $tool,
            $this->tools(),
        );
        $unannotatedRegistry = $this->createStub(McpToolRegistry::class);
        $unannotatedRegistry->method('toolsFor')->willReturn($unannotated);

        foreach ([[$approve, $this->registry()], [$this->server(), $unannotatedRegistry]] as [$server, $registry]) {
            $client = $this->createMock(McpClient::class);
            $client->expects(self::never())->method('callTool');

            $arguments = (new OpenCloudSpaceArguments($client, $registry, new NullLogger()))
                ->complete($server, $this->tool('read_file'), ['space' => 'Projects', 'path' => 'a.md'], '');

            self::assertSame(['space' => 'Projects', 'path' => 'a.md'], $arguments);
        }
    }

    public function testNoListOrNoSinglePersonalSpaceChangesNothing(): void
    {
        $failing = $this->createStub(McpClient::class);
        $failing->method('callTool')->willThrowException(new McpClientException('timed out'));
        $twoPersonal = $this->client([
            ['name' => 'Ada', 'type' => 'personal', 'id' => 'a$1'],
            ['name' => 'Bob', 'type' => 'personal', 'id' => 'b$2'],
        ]);

        foreach ([$failing, $twoPersonal] as $client) {
            $arguments = (new OpenCloudSpaceArguments($client, $this->registry(), new NullLogger()))
                ->complete($this->server(), $this->tool('read_file'), ['space' => 'Projects', 'path' => 'a.md'], '');

            self::assertSame(['space' => 'Projects', 'path' => 'a.md'], $arguments);
        }
    }

    public function testThePlannerHintNamesTheSpaceRuleAndTheReadAfterASearch(): void
    {
        $tools = $this->tools();
        $hint = OpenCloudSpaceArguments::plannerHint($tools);

        self::assertStringContainsString("leave it out for the person's own files", $hint);
        self::assertStringContainsString('add another mcp_fetch node after it with params.tool "read_file" and inputs.arguments {"space": "$nX.space", "path": "$nX.path"}', $hint);
        self::assertSame('', OpenCloudSpaceArguments::plannerHint(array_values(array_filter($tools, static fn (array $tool): bool => 'list_spaces' !== $tool['name']))));
    }

    private function completer(): OpenCloudSpaceArguments
    {
        return new OpenCloudSpaceArguments($this->client([
            ['name' => 'Test User', 'type' => 'personal', 'id' => self::PERSONAL_ID],
            ['name' => 'Shares', 'type' => 'virtual', 'id' => 'a0ca6a90$a0ca6a90'],
        ]), $this->registry(), new NullLogger());
    }

    /**
     * @param list<array<string, string>> $spaces
     */
    private function client(array $spaces): McpClient
    {
        $client = $this->createStub(McpClient::class);
        $client->method('callTool')->willReturnCallback(static fn (McpServerConfig $server, string $tool): array => 'list_spaces' === $tool ? [
            'content' => [['type' => 'text', 'text' => 'the spaces']],
            'isError' => false,
            'structuredContent' => ['spaces' => $spaces],
        ] : throw new McpClientException('only list_spaces is expected'));

        return $client;
    }

    private function registry(): McpToolRegistry
    {
        $registry = $this->createStub(McpToolRegistry::class);
        $registry->method('toolsFor')->willReturn($this->tools());

        return $registry;
    }

    private function server(string $toolPolicy = ''): McpServerConfig
    {
        $server = $this->createStub(McpServerConfig::class);
        $server->method('getId')->willReturn(95);
        $server->method('getToolPolicy')->willReturn($toolPolicy);

        return $server;
    }

    /**
     * @return array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}
     */
    private function tool(string $name): array
    {
        foreach ($this->tools() as $tool) {
            if ($name === $tool['name']) {
                return $tool;
            }
        }
        self::fail('no tool '.$name);
    }

    /**
     * Tools as OpenCloud's MCP server lists them to a client that shows no
     * views: the recorded excerpt, plus list_spaces and read_file.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, mixed>}>
     */
    private function tools(): array
    {
        $listed = json_decode((string) file_get_contents(__DIR__.'/../../../Fixtures/mcp-apps/opencloud-mcp-tools-list-text.json'), true);
        $readOnly = ['readOnlyHint' => true, 'idempotentHint' => false, 'openWorldHint' => false];
        $listed['result']['tools'][] = [
            'name' => 'list_spaces',
            'description' => 'List the OpenCloud spaces the user sees: the personal space, project spaces and shares, each with its name and id.',
            'inputSchema' => ['type' => 'object', 'additionalProperties' => false],
            'annotations' => $readOnly + ['title' => 'List the spaces'],
        ];
        $listed['result']['tools'][] = [
            'name' => 'read_file',
            'description' => 'Read a file of a space as text: markdown, plain text, CSV and other text as written, a PDF by its text layer.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'space' => ['type' => 'string', 'description' => 'the space, by its name or id as list_spaces gives it'],
                    'path' => ['type' => 'string', 'description' => "the file's path in the space, like guides/restore.md"],
                ],
                'required' => ['space', 'path'],
                'additionalProperties' => false,
            ],
            'annotations' => $readOnly + ['title' => 'Read a file'],
        ];
        $tools = [];
        foreach ($listed['result']['tools'] as $tool) {
            $tools[] = [
                'name' => $tool['name'],
                'description' => $tool['description'] ?? '',
                'inputSchema' => $tool['inputSchema'] ?? [],
                'annotations' => $tool['annotations'] ?? [],
            ];
        }

        return $tools;
    }
}
