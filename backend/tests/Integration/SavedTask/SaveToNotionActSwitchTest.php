<?php

declare(strict_types=1);

namespace App\Tests\Integration\SavedTask;

use App\Entity\McpServerConfig;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Repository\ConfigRepository;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Mcp\McpOAuthState;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Security\EncryptionService;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A Saved Task that names "Save to Notion" in its own steps runs that step
 * without a planner, so nothing hid it while "Act in connected tools"
 * (`MULTITASK.MCP_ACTION_ENABLED`) is off. The step asks the switch itself:
 * off, nothing reaches Notion and no approval is asked for.
 *
 * The Saved Task runner, the plan and the step are the real ones; the MCP
 * client is a stand-in that records every tool call.
 */
final class SaveToNotionActSwitchTest extends KernelTestCase
{
    use SavedTaskRunFixtures;

    private const PAGE = 'https://www.notion.so/Team-Notes-39797ad60eb3806db59eef7653838664';

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $calls;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->calls = new \ArrayObject();
        static::getContainer()->set(McpClient::class, $this->recordingNotion());
    }

    public function testWithActOnTheStepCreatesThePage(): void
    {
        $run = $this->runSavingToNotion(client: '1', act: '1', unattended: true);

        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $run->getStatus(), (string) $run->getError());
        self::assertSame(['notion-create-pages'], $this->calls->getArrayCopy());
    }

    /**
     * Unattended: the task may write without asking. Asks first: it would
     * wait for an approval, which the switch makes pointless. The MCP client
     * switch holds the same way.
     */
    #[TestWith(['1', '0', true], 'act off, unattended')]
    #[TestWith(['1', '0', false], 'act off, asks first')]
    #[TestWith(['0', '1', false], 'client off, asks first')]
    public function testWhileTheStepMayNotActItDoesNotReachNotion(string $client, string $act, bool $unattended): void
    {
        $run = $this->runSavingToNotion($client, $act, $unattended);

        self::assertSame([], $this->calls->getArrayCopy(), 'The step wrote to Notion while it may not act.');
        self::assertNotSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus(), 'The run asks to approve a step the switches forbid.');
    }

    private function runSavingToNotion(string $client, string $act, bool $unattended): SavedTaskRun
    {
        $owner = $this->taskOwner('notion-act');
        $this->notionConnected($owner);
        $config = static::getContainer()->get(ConfigRepository::class);
        $config->setValue((int) $owner->getId(), McpClientConfig::CONFIG_GROUP, McpClientConfig::KEY_CLIENT_ENABLED, $client);
        $config->setValue((int) $owner->getId(), MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, $act);

        $task = $this->taskWithSteps($owner, 'Write the weekly note', [
            ['id' => 'n1', 'capability' => 'chat', 'depends_on' => [], 'inputs' => [], 'params' => []],
            ['id' => 'n2', 'capability' => 'save_to_notion', 'depends_on' => ['n1'], 'inputs' => ['text' => '$n1.text'], 'params' => ['page' => self::PAGE]],
        ], 'n1');
        $task->setAllowUnattended($unattended);
        $this->em->flush();

        return $this->runTask($task);
    }

    /** Notion with a page-creating tool that writes without asking, as the connection's default for a write. */
    private function recordingNotion(): McpClient
    {
        /** @var \ArrayObject<int, string> $calls */
        $calls = $this->calls;
        $mcp = $this->createStub(McpClient::class);
        $mcp->method('listTools')->willReturn([[
            'name' => 'notion-create-pages',
            'description' => 'Creates pages',
            'inputSchema' => ['type' => 'object'],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false],
        ]]);
        $mcp->method('callTool')->willReturnCallback(static function (McpServerConfig $server, string $tool) use ($calls): array {
            $calls[] = $tool;

            return ['content' => [['type' => 'text', 'text' => '{"pages":[{"url":"https://www.notion.so/0123456789abcdef0123456789abcdef"}]}']], 'isError' => false];
        });

        return $mcp;
    }

    private function notionConnected(User $owner): void
    {
        $server = (new McpServerConfig())
            ->setUserId((int) $owner->getId())
            ->setName('Notion')
            ->setUrl('https://mcp.notion.com/mcp')
            ->setAuthMode(McpServerConfig::AUTH_MODE_OAUTH)
            ->setEnabled(true);
        $server->setDecryptedOAuthState(new McpOAuthState(
            resource: 'https://mcp.notion.com/mcp',
            status: McpOAuthState::STATUS_CONNECTED,
            accessToken: 'at-test',
        ), static::getContainer()->get(EncryptionService::class));
        $this->em->persist($server);
        $this->em->flush();
    }
}
