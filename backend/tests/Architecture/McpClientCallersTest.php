<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Every place that reads from or acts in a connection through `McpClient`,
 * and the switch it answers to.
 *
 * "Read from connected tools" (`MULTITASK.MCP_FETCH_ENABLED`) and "Act in
 * connected tools" (`MULTITASK.MCP_ACTION_ENABLED`) decide what the assistant
 * reads or does in a connection on its own. They are not asked inside
 * `McpClient`: each caller asks them, or is reached only through a caller
 * that does. So a new caller is a new way past the switches until someone
 * reads it.
 *
 * This is a source scan. The lists name every file that calls a tool or
 * reads a resource today, directly or through one of the two classes that
 * wrap the client for others (`McpToolExecutor`, `NotionGateway::call()`),
 * with the gate in front of it, so a new caller shows up in the diff of
 * this test and is read in review.
 */
final class McpClientCallersTest extends TestCase
{
    /**
     * The files that call `McpClient` to read or act, and the gate in front
     * of each.
     *
     * @var array<string, string>
     */
    private const CALLERS = [
        'Service/Mcp/ConfluenceLinkedPageReader.php' => 'A pasted link; only through LinkedContentReader, which asks Read, the topic\'s MCP data sources and its server list, and skips widget turns.',
        'Service/Mcp/JiraLinkedIssueReader.php' => 'A pasted link; only through LinkedContentReader, as the Confluence reader.',
        'Service/Mcp/NotionLinkedPageReader.php' => 'A pasted link; only through LinkedContentReader, as the Confluence reader.',
        'Service/Mcp/AtlassianToolArguments.php' => 'Finds the cloud id a read or an action needs; reached from McpFetchRunner (Read), McpActionRunner (Act) and the Jira link reader.',
        'Service/Mcp/OpenCloudSpaceArguments.php' => 'Finds the space a read needs; reached from McpFetchRunner (Read) through McpFetchArguments.',
        'Service/Mcp/Notion/NotionGateway.php' => 'Wraps the client for Notion; its callers are in USERS_OF_THE_WRAPPERS.',
        'Service/Mcp/Notion/NotionPageWrite.php' => 'Writes a Notion page; built only by McpActionRunner (Act).',
        'Service/Mcp/Notion/NotionImageAttach.php' => 'Attaches the images of a Notion page; reached from McpFetchRunner (Read).',
        'Service/Mcp/Notion/NotionAccountReader.php' => 'Reads which Notion account is connected, for the Notion app (NotionConnectionService); no content of a page.',
        'Service/Tool/Execution/McpToolExecutor.php' => 'Runs a tool of a connection; the classes that build it are in USERS_OF_THE_WRAPPERS.',
    ];

    /**
     * The files that build `McpToolExecutor` or call `NotionGateway::call()`,
     * and the gate in front of each.
     *
     * @var array<string, string>
     */
    private const USERS_OF_THE_WRAPPERS = [
        'AI/Messages/Tools/GatewayOwnedCall.php' => 'Messages API: a tool the registry offers (McpClientToolSource asks Read or Act), or with the registry off one GatewayToolCatalog offers (McpToolCatalogAdapter::allowedKinds asks Read or Act).',
        'AI/OpenAI/OpenAiGatewayToolLoop.php' => 'OpenAI-compatible API: the tools OpenAiGatewayToolCatalog offers (McpToolCatalogAdapter asks Read or Act).',
        'MessageHandler/ResumeApprovalCommandHandler.php' => 'Runs an approved call; the tool is looked up in the registry again (McpClientToolSource asks Read or Act).',
        'Service/Chat/Loop/ChatRunNotion.php' => 'save_to_notion in a chat run; asks Act.',
        'Service/Mcp/Notion/NotionFileUpload.php' => 'Puts a file on a Notion page: for ChatRunNotion and SaveToNotionRunner, and for the person\'s own "add a file" in the Notion app (NotionFilePush).',
        'Service/Mcp/Notion/NotionWatchService.php' => 'Notion pages the person watches; follows MCP / CLIENT_ENABLED, not Read.',
        'Service/Multitask/Execution/Runner/McpActionRunner.php' => 'The mcp_action step; asks Act, and Read for what it reads first.',
        'Service/Multitask/Execution/Runner/McpFetchRunner.php' => 'The mcp_fetch step; asks Read.',
        'Service/Multitask/Execution/Runner/SaveToNotionRunner.php' => 'The save_to_notion step; asks the MCP client and Act, also in a Saved Task that names it in its own steps.',
        'Service/Multitask/Execution/Runner/ToolCallRunner.php' => 'A Saved Task step "Use a tool"; the tool is looked up in the registry (McpClientToolSource asks Read or Act).',
    ];

    public function testOnlyTheKnownFilesCallAConnection(): void
    {
        $found = [];
        foreach ($this->sources() as $file => $code) {
            // `$this->callTool(` is a method of the caller's own, not the client.
            if (1 === preg_match('/(?<!\$this)->(callTool|readResource|listResources)\(/', $code)) {
                $found[] = $file;
            }
        }
        $known = array_keys(self::CALLERS);
        sort($known);

        self::assertSame($known, $found, 'A file calls a tool or reads a resource of a connection and is not on the list, or the list names a file that no longer does. Say in CALLERS which switch gates it, in the same pull request.');
    }

    public function testOnlyTheKnownFilesCallAConnectionThroughAWrapper(): void
    {
        $found = [];
        foreach ($this->sources() as $file => $code) {
            $buildsExecutor = 1 === preg_match('/new\s+McpToolExecutor\(/', $code);
            $callsNotion = 1 === preg_match('/NotionGateway\s+\$(\w+)/', $code, $gateway)
                && 1 === preg_match('/->'.$gateway[1].'->call\(/', $code);
            if ($buildsExecutor || $callsNotion) {
                $found[] = $file;
            }
        }
        $known = array_keys(self::USERS_OF_THE_WRAPPERS);
        sort($known);

        self::assertSame($known, $found, 'A file builds McpToolExecutor or calls NotionGateway::call() and is not on the list, or the list names a file that no longer does. Say in USERS_OF_THE_WRAPPERS which switch gates it, in the same pull request.');
    }

    /**
     * @return array<string, string> path under src/ => code
     */
    private function sources(): array
    {
        static $sources = null;
        if (null !== $sources) {
            return $sources;
        }

        $root = dirname(__DIR__, 2).'/src';
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && 'php' === $file->getExtension()) {
                $sources[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($sources);

        return $sources;
    }
}
