<?php

declare(strict_types=1);

namespace App\Tests\Integration\Mcp;

use App\Controller\StreamController;
use App\Entity\ApiKey;
use App\Entity\Approval;
use App\Entity\Chat;
use App\Entity\McpServerConfig;
use App\Entity\Message;
use App\Entity\Prompt;
use App\Entity\PromptMeta;
use App\Entity\SavedTaskRun;
use App\Entity\User;
use App\Message\ResumeApprovalCommand;
use App\Message\ResumeSavedTaskRunCommand;
use App\Repository\ConfigRepository;
use App\Service\Chat\Loop\ChatRunApprovals;
use App\Service\Config\LayeredConfigResolver;
use App\Service\Hub\HubSharing;
use App\Service\Mcp\McpClient;
use App\Service\Mcp\McpClientConfig;
use App\Service\Multitask\Execution\NodeContext;
use App\Service\Multitask\Execution\NodeResult;
use App\Service\Multitask\Execution\Runner\McpActionRunner;
use App\Service\Multitask\Execution\Runner\McpFetchRunner;
use App\Service\Multitask\MultitaskRoutingConfig;
use App\Service\Multitask\Plan\Capability;
use App\Service\Multitask\Plan\TaskNode;
use App\Service\Security\EncryptionService;
use App\Service\Security\SsrfGuard;
use App\Service\Tool\ToolsConfig;
use App\Tests\Integration\SavedTask\SavedTaskRunFixtures;
use App\Tests\Trait\AuthenticatedTestTrait;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What a person sets for each tool of an MCP connection (Auto, Approve or
 * Block), and the switches that allow reading from and acting through
 * connected tools, hold on every path that calls it: a Hub call with an API key
 * (`/mcp` relays to the same service), a step of the chat's plan, a Saved
 * Task step, a web chat turn on the chat loop, and the worker that runs a
 * call once it is approved. The
 * connection, its stored permissions, the tool registry, the gate, the
 * approvals and the worker's handlers are the real ones; only the remote MCP
 * server is a stand-in that counts its tool calls.
 */
final class McpToolPermissionsEnforcedTest extends WebTestCase
{
    use AuthenticatedTestTrait;
    use SavedTaskRunFixtures;

    private const KEY = 'sk_mcp_permissions_test_000000000000000000000000000000000000001';
    private const READ = 'find_notes';
    private const WRITE = 'add_note';
    private const DELETE = 'wipe_notes';
    /** The queue the approval and resume commands go to; the worker takes them from there. */
    private const QUEUE = 'async_ai_high';

    private KernelBrowser $client;
    private int $ownerId;
    private int $serverId;
    private string $topic;

    /** @var \ArrayObject<int, string> the tools the server ran, in order */
    private \ArrayObject $calls;

    /** @var array<string, string> tool => its name in the Hub */
    private array $hubNames = [];

    /** @var list<Envelope> commands for the worker, taken from the queue before the next request empties it */
    private array $queued = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Keeps the counting server for every request of a test.
        $this->client->disableReboot();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->calls = new \ArrayObject();
        static::getContainer()->set(McpClient::class, $this->countingServer());

        $owner = $this->taskOwner('mcp-permissions');
        $this->ownerId = (int) $owner->getId();
        $config = $this->config();
        $config->setValue($this->ownerId, McpClientConfig::CONFIG_GROUP, McpClientConfig::KEY_CLIENT_ENABLED, '1');
        $config->setValue($this->ownerId, MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, '1');
        $config->setValue($this->ownerId, MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, '1');
        $config->setValue($this->ownerId, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_HUB_ENABLED, '1');
        $this->approvals(true);

        $server = (new McpServerConfig())->setUserId($this->ownerId)->setName('Notes')->setUrl('https://8.8.8.8/mcp')->setEnabled(true);
        $this->em->persist($server);
        $key = new ApiKey();
        $key->setOwner($owner);
        $key->setKey(self::KEY);
        $key->setName('MCP permissions test');
        $key->setStatus('active');
        $key->setScopes(['hub:write']);
        $this->em->persist($key);
        $this->em->flush();
        $this->serverId = (int) $server->getId();
        $config->upsertValue($this->ownerId, HubSharing::CONFIG_GROUP, HubSharing::KIND_MCP.':'.$this->serverId, 'all');
        $this->topic = $this->topicWithMcp('Notes chat');
        $this->hubNames = $this->hubNames();
    }

    public function testEachChoiceIsSavedAndDefaultPutsTheToolBack(): void
    {
        self::assertSame([self::WRITE => 'auto', self::READ => 'auto', self::DELETE => 'approve'], $this->outcomes(), 'read and write run, a destructive tool asks');

        // The server takes Auto for a destructive tool without a confirmation:
        // the person may set any tool to any outcome (§0 #3 of
        // _devextras/planning/2026-archive/20261117-mcp-tool-permissions/00_master_plan.md);
        // asking first is the permissions page's dialog.
        $this->permissions([self::READ => 'block', self::WRITE => 'approve', self::DELETE => 'auto']);
        $this->em->clear();
        self::assertSame([self::WRITE => 'approve', self::READ => 'block', self::DELETE => 'auto'], $this->outcomes());

        $this->permissions([self::READ => 'default', self::DELETE => 'default']);
        self::assertSame([self::WRITE => 'approve', self::READ => 'auto', self::DELETE => 'approve'], $this->outcomes());

        $this->permissions([self::READ => 'block', self::WRITE => 'never'], 422);
        self::assertSame([self::WRITE => 'approve', self::READ => 'auto', self::DELETE => 'approve'], $this->outcomes(), 'a refused change writes nothing');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnAutoToolRunsOnEveryPath(bool $approvals): void
    {
        $this->approvals($approvals);

        self::assertSame('done', $this->viaHub(self::READ));
        self::assertTrue($this->viaChatStep(Capability::McpFetch, self::READ)->isSuccessful());
        self::assertTrue($this->viaChatStep(Capability::McpAction, self::WRITE)->isSuccessful());
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->viaSavedTask(Capability::McpFetch, self::READ)->getStatus());
        // A Saved Task runs a write on its own only when its owner allowed that.
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->viaSavedTask(Capability::McpAction, self::WRITE, unattended: true)->getStatus());
        self::assertNull($this->viaLoop(self::READ), 'a web chat turn runs the read without asking');
        self::assertNull($this->viaLoop(self::WRITE));

        self::assertSame([self::READ, self::READ, self::WRITE, self::READ, self::WRITE, self::READ, self::WRITE], $this->calls->getArrayCopy());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testABlockedToolReachesTheServerOnNoPath(bool $approvals): void
    {
        $this->permissions([self::READ => 'block', self::WRITE => 'block']);
        $this->approvals($approvals);

        self::assertSame('not_found', $this->viaHub(self::READ), 'the Hub does not offer a blocked tool');
        self::assertSame('not_found', $this->viaHub(self::WRITE));
        self::assertFalse($this->viaChatStep(Capability::McpFetch, self::READ)->isSuccessful());
        self::assertFalse($this->viaChatStep(Capability::McpAction, self::WRITE)->isSuccessful());
        // A run ends either way; whether the tool ran is what the server saw.
        $this->viaSavedTask(Capability::McpFetch, self::READ);
        $this->viaSavedTask(Capability::McpAction, self::WRITE, unattended: true);
        self::assertNull($this->viaLoop(self::READ), 'a web chat turn asks for no approval of a blocked tool');
        self::assertNull($this->viaLoop(self::WRITE));

        self::assertSame([], $this->calls->getArrayCopy());
    }

    public function testAToolOnApproveRunsOnceAfterTheApprovalAndNotAfterARejection(): void
    {
        $this->permissions([self::READ => 'approve', self::WRITE => 'approve']);

        $asked = $this->hubCall(self::WRITE, 'Meeting moved');
        self::assertSame(['approval_required', 202], [$asked['status'], $this->client->getResponse()->getStatusCode()]);
        $this->decide((int) $asked['approval']['id'], 'approve');
        self::assertSame('done', $this->hubCall(self::WRITE, 'Meeting moved')['status']);
        self::assertSame('approval_required', $this->hubCall(self::WRITE, 'Meeting moved')['status'], 'an approval runs one call');
        $rejected = $this->hubCall(self::WRITE, 'Delete the budget');
        $this->decide((int) $rejected['approval']['id'], 'reject');
        self::assertSame('rejected', $this->hubCall(self::WRITE, 'Delete the budget')['status']);
        self::assertSame([self::WRITE], $this->calls->getArrayCopy(), 'the Hub ran the approved call only');

        $step = $this->viaChatStep(Capability::McpAction, self::WRITE);
        self::assertTrue($step->isWaitingApproval(), 'a step of the chat waits for the person');
        // A read is no write a Saved Task would ask for anyway: it waits because of the connection's choice.
        $run = $this->viaSavedTask(Capability::McpFetch, self::READ);
        self::assertSame(SavedTaskRun::STATUS_WAITING_APPROVAL, $run->getStatus());
        $this->runWorker();
        self::assertSame([self::WRITE], $this->calls->getArrayCopy(), 'nothing runs while it waits');

        $taskApproval = $this->approvalOf($run);
        $this->decide((int) $step->metadata['approval_id'], 'approve');
        $this->decide($taskApproval, 'approve');
        $this->runWorker();

        self::assertSame([self::WRITE, self::WRITE, self::READ], $this->calls->getArrayCopy());
        self::assertSame(Approval::STATUS_EXECUTED, $this->approvalStatus((int) $step->metadata['approval_id']));
        self::assertSame(Approval::STATUS_EXECUTED, $this->approvalStatus($taskApproval));
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->em->find(SavedTaskRun::class, $run->getId())?->getStatus());
        // The worker gets each command once more, as after a retry.
        foreach ([(int) $step->metadata['approval_id'], $taskApproval] as $approval) {
            static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope(new ResumeApprovalCommand($approval), [new ReceivedStamp(self::QUEUE)]));
        }
        $this->runWorker();
        self::assertCount(3, $this->calls, 'an approval runs its call once');
    }

    public function testOnTheChatLoopAToolOnApproveRunsOnceAfterTheApprovalAndNotAfterARejection(): void
    {
        $this->permissions([self::READ => 'approve', self::WRITE => 'approve']);

        $approved = $this->viaLoop(self::WRITE, 'Meeting moved');
        self::assertNotNull($approved, 'the run waits for the person');
        $this->runWorker();
        self::assertSame([], $this->calls->getArrayCopy(), 'nothing runs while the run waits');

        $this->decide($approved, 'approve');
        $this->runWorker();
        self::assertSame([self::WRITE], $this->calls->getArrayCopy(), 'the approved call runs once the run goes on');
        self::assertSame(Approval::STATUS_EXECUTED, $this->approvalStatus($approved));
        // The worker gets the command once more, as after a retry.
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope(new ResumeApprovalCommand($approved), [new ReceivedStamp(self::QUEUE)]));
        $this->runWorker();
        self::assertCount(1, $this->calls, 'an approval runs its call once');

        $rejected = $this->viaLoop(self::WRITE, 'Delete the budget');
        self::assertNotNull($rejected);
        $this->decide($rejected, 'reject');
        $this->runWorker();
        self::assertSame([self::WRITE], $this->calls->getArrayCopy(), 'a rejected call does not run');
        self::assertSame(Approval::STATUS_REJECTED, $this->approvalStatus($rejected));
    }

    public function testABlockSetAfterTheApprovalStillHolds(): void
    {
        $this->permissions([self::READ => 'approve', self::WRITE => 'approve']);
        $hub = (int) $this->hubCall(self::WRITE, 'Meeting moved')['approval']['id'];
        $chat = (int) $this->viaChatStep(Capability::McpAction, self::WRITE)->metadata['approval_id'];
        $task = $this->approvalOf($this->viaSavedTask(Capability::McpFetch, self::READ));
        $loop = $this->viaLoop(self::WRITE, 'Meeting moved');
        self::assertNotNull($loop, 'the web chat turn waits for the person');
        foreach ([$hub, $chat, $task, $loop] as $approval) {
            $this->decide($approval, 'approve');
        }

        $this->permissions([self::READ => 'block', self::WRITE => 'block']);
        $this->runWorker();

        self::assertSame('not_found', $this->hubCall(self::WRITE, 'Meeting moved')['status']);
        self::assertSame(Approval::STATUS_FAILED, $this->approvalStatus($chat), 'the worker does not run an approved call that is blocked now');
        self::assertSame(Approval::STATUS_FAILED, $this->approvalStatus($loop), 'the run does not run an approved call that is blocked now');
        self::assertSame([], $this->calls->getArrayCopy());
    }

    public function testWithApprovalsOffAToolOnApproveDoesNotRun(): void
    {
        $this->permissions([self::READ => 'approve', self::WRITE => 'approve']);
        $this->approvals(false);

        self::assertSame('not_found', $this->viaHub(self::WRITE), 'the Hub does not offer a tool that cannot be approved');
        self::assertFalse($this->viaChatStep(Capability::McpFetch, self::READ)->isSuccessful());
        self::assertFalse($this->viaChatStep(Capability::McpAction, self::WRITE)->isSuccessful());
        $this->viaSavedTask(Capability::McpFetch, self::READ);
        $this->viaSavedTask(Capability::McpAction, self::WRITE, unattended: true);
        self::assertNull($this->viaLoop(self::READ), 'a web chat turn cannot ask while approvals are off');
        self::assertNull($this->viaLoop(self::WRITE));

        self::assertSame([], $this->calls->getArrayCopy());
    }

    /**
     * The admin field MCP_CLIENT_ENABLED promises that no call is made while
     * it is off; the connections stay in place.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWithTheMcpClientOffNoPathCallsTheServer(bool $approvals): void
    {
        $this->approvals($approvals);
        $this->clientSwitch('0');

        self::assertSame('not_found', $this->viaHub(self::READ), 'the Hub offers no connection while the client is off');
        self::assertFalse($this->viaChatStep(Capability::McpFetch, self::READ)->isSuccessful());
        self::assertFalse($this->viaChatStep(Capability::McpAction, self::WRITE)->isSuccessful());
        $this->viaToolStep(self::READ);
        self::assertNull($this->viaLoop(self::READ, offered: false), 'a web chat turn offers no connection while the client is off');
        self::assertNull($this->viaLoop(self::WRITE, offered: false));
        self::assertSame([], $this->calls->getArrayCopy());

        $this->clientSwitch('1');
        self::assertSame(SavedTaskRun::STATUS_COMPLETED, $this->viaToolStep(self::READ)->getStatus());
        self::assertNull($this->viaLoop(self::READ));
        self::assertSame([self::READ, self::READ], $this->calls->getArrayCopy(), 'switched on again, the same steps call the server');
    }

    /**
     * "Read from connected tools" (MULTITASK.MCP_FETCH_ENABLED) and "Act
     * through connected tools" (MCP_ACTION_ENABLED) hold on every path: with
     * one off, no path makes that kind of call, the other kind still runs, and
     * switched on again the call runs.
     */
    #[TestWith([MultitaskRoutingConfig::KEY_MCP_FETCH_ENABLED, Capability::McpFetch, self::READ, self::WRITE])]
    #[TestWith([MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED, Capability::McpAction, self::WRITE, self::READ])]
    public function testWithReadingOrActingOffNoPathMakesThatKindOfCall(string $switch, Capability $capability, string $refused, string $other): void
    {
        $this->setSwitch(MultitaskRoutingConfig::CONFIG_GROUP, $switch, '0');

        self::assertSame('not_found', $this->viaHub($refused), 'the Hub does not offer it');
        self::assertFalse($this->viaChatStep($capability, $refused)->isSuccessful());
        $this->viaToolStep($refused);
        self::assertNull($this->viaLoop($refused), 'a web chat turn does not offer it');
        self::assertSame([], $this->calls->getArrayCopy(), 'no path calls the server: Hub, plan step, Saved Task step, web chat turn');

        self::assertNull($this->viaLoop($other));
        self::assertSame([$other], $this->calls->getArrayCopy(), 'the other kind of call still runs');

        $this->setSwitch(MultitaskRoutingConfig::CONFIG_GROUP, $switch, '1');
        self::assertNull($this->viaLoop($refused));
        self::assertSame([$other, $refused], $this->calls->getArrayCopy(), 'switched on again, the web chat turn makes the call');
    }

    /**
     * Turned off between the approval and the call, the MCP client switch and
     * "Act through connected tools" each stop the approved write.
     */
    #[TestWith([McpClientConfig::CONFIG_GROUP, McpClientConfig::KEY_CLIENT_ENABLED])]
    #[TestWith([MultitaskRoutingConfig::CONFIG_GROUP, MultitaskRoutingConfig::KEY_MCP_ACTION_ENABLED])]
    public function testSwitchingOffAfterTheApprovalStopsTheCall(string $group, string $switch): void
    {
        $this->permissions([self::READ => 'approve', self::WRITE => 'approve']);
        $loop = $this->viaLoop(self::WRITE, 'Meeting moved');
        self::assertNotNull($loop, 'the web chat turn waits for the person');
        $this->decide($loop, 'approve');

        $this->setSwitch($group, $switch, '0');
        $this->runWorker();

        self::assertSame(Approval::STATUS_FAILED, $this->approvalStatus($loop), 'the card says the approved call did not run');
        self::assertSame([], $this->calls->getArrayCopy());
    }

    private function clientSwitch(string $value): void
    {
        $this->setSwitch(McpClientConfig::CONFIG_GROUP, McpClientConfig::KEY_CLIENT_ENABLED, $value);
    }

    /** The owner's own row of a switch, read fresh by the next request. */
    private function setSwitch(string $group, string $key, string $value): void
    {
        $this->config()->setValue($this->ownerId, $group, $key, $value);
        static::getContainer()->get(LayeredConfigResolver::class)->reset();
    }

    /**
     * The remote server: three tools, and a record of every tool it ran.
     */
    private function countingServer(): McpClient
    {
        $tools = [
            ['name' => self::READ, 'description' => 'Finds notes', 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => true]],
            ['name' => self::WRITE, 'description' => 'Adds a note', 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]], 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false]],
            ['name' => self::DELETE, 'description' => 'Deletes every note', 'inputSchema' => ['type' => 'object', 'properties' => []], 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true]],
        ];
        $calls = $this->calls;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($tools, $calls): MockResponse {
            $body = json_decode((string) ($options['body'] ?? ''), true);
            $rpc = is_array($body) ? (string) ($body['method'] ?? '') : '';
            if ('POST' !== $method || str_starts_with($rpc, 'notifications/')) {
                return new MockResponse('', ['http_code' => 202]);
            }
            if ('tools/call' === $rpc) {
                $calls[] = (string) ($body['params']['name'] ?? '');
            }
            $result = match ($rpc) {
                'initialize' => ['protocolVersion' => McpClient::PROTOCOL_VERSION, 'capabilities' => ['tools' => new \stdClass()], 'serverInfo' => ['name' => 'notes', 'version' => '1']],
                'tools/list' => ['tools' => $tools],
                'tools/call' => ['content' => [['type' => 'text', 'text' => 'Note saved.']], 'isError' => false],
                default => new \stdClass(),
            };

            return new MockResponse((string) json_encode(['jsonrpc' => '2.0', 'id' => $body['id'] ?? 1, 'result' => $result]), [
                'http_code' => 200,
                'response_headers' => ['content-type' => 'application/json'],
            ]);
        });
        $container = static::getContainer();

        return new McpClient($http, $container->get(SsrfGuard::class), $container->get(EncryptionService::class), $container->get(McpClientConfig::class), new NullLogger());
    }

    /** A Hub call with the API key, the way an MCP client or a script makes it; the Hub's status. */
    private function viaHub(string $tool): string
    {
        return (string) $this->hubCall($tool, 'Q3')['status'];
    }

    /**
     * @return array<string, mixed>
     */
    private function hubCall(string $tool, string $text): array
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', '/api/v1/hub/call', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => self::KEY], content: (string) json_encode([
            'tool' => $this->hubNames[$tool],
            'arguments' => ['text' => $text],
        ]));

        return $this->json();
    }

    /**
     * A web chat turn, which runs on the chat loop: the dev model lists the
     * connection's tools, opens this one and calls it
     * ({@see \App\AI\Provider\TestMcpLoopCalls}). With no connection to
     * offer, the model answers at once and no run starts. The approval the
     * run waits for, or null when it asked for none.
     */
    private function viaLoop(string $tool, string $text = 'Q3', bool $offered = true): ?int
    {
        $chat = (new Chat())->setUserId($this->ownerId)->setTitle('Notes')->setSource('web');
        $this->em->persist($chat);
        $this->em->flush();
        $this->authenticate();
        // The frames go into the response instead of the test's output.
        (new \ReflectionProperty(StreamController::class, 'sseCaptureMode'))->setValue(static::getContainer()->get(StreamController::class), true);
        $this->client->request('POST', '/api/v1/messages/stream', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'message' => sprintf('mcp:%s {"text":"%s"}', $tool, $text),
            'chatId' => (int) $chat->getId(),
            // The test's earlier turns stay out of the prompt, so the dev model reads only this one.
            'disableMemories' => '1',
        ]));
        self::assertResponseIsSuccessful();
        $frames = (string) $this->client->getInternalResponse()->getContent();
        $runs = 1 === preg_match('/"run_id":"([0-9A-Z]{26})"/', $frames, $run);
        self::assertSame($offered, $runs, ($offered ? 'the turn ran on the chat loop: ' : 'no run starts without a connection to offer: ').substr($frames, -800));
        $this->takeQueued();
        if (!$runs) {
            return null;
        }
        $approval = $this->em->getRepository(Approval::class)->findOneBy(['requestedBy' => ChatRunApprovals::requestedBy($run[1])]);

        return $approval?->getId();
    }

    /** One step of the plan of a chat turn, as the turn runs it. */
    private function viaChatStep(Capability $capability, string $tool): NodeResult
    {
        $message = $this->storedQuestion();
        $runner = static::getContainer()->get(Capability::McpFetch === $capability ? McpFetchRunner::class : McpActionRunner::class);

        return $runner->run($this->step($capability, $tool), new NodeContext($message, [], $this->ownerId, ['topic' => $this->topic]));
    }

    /** An approval runs only while the message it was asked for is there. */
    private function storedQuestion(): Message
    {
        $chat = (new Chat())->setUserId($this->ownerId)->setTitle('Notes')->setSource('web');
        $message = (new Message())
            ->setUserId($this->ownerId)
            ->setChat($chat)
            ->setTrackingId(time())
            ->setProviderIndex('WEB')
            ->setUnixTimestamp(time())
            ->setDateTime(date('YmdHis'))
            ->setDirection('IN')
            ->setStatus('complete')
            ->setText('Please take a note in Notes.');
        $this->em->persist($chat);
        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    /** A Saved Task whose one step calls the tool, run the way "Run now" runs it. */
    private function viaSavedTask(Capability $capability, string $tool, bool $unattended = false): SavedTaskRun
    {
        return $this->viaTaskStep($this->step($capability, $tool), $unattended);
    }

    /** A Saved Task step "Use a tool" that names the connection's tool, as the task editor saves it. */
    private function viaToolStep(string $tool): SavedTaskRun
    {
        return $this->viaTaskStep(new TaskNode('n1', Capability::ToolCall, [], ['text' => 'Q3'], ['tool' => sprintf('mcp:%d:%s', $this->serverId, $tool)]));
    }

    private function viaTaskStep(TaskNode $step, bool $unattended = false): SavedTaskRun
    {
        $owner = $this->em->find(User::class, $this->ownerId);
        self::assertNotNull($owner);
        $task = $this->taskWithSteps($owner, 'Notes task', [[
            'id' => $step->id, 'capability' => $step->capability->value, 'depends_on' => [], 'inputs' => $step->inputs, 'params' => $step->params,
        ]], null);
        $task->setAllowUnattended($unattended);
        $prompt = $this->em->find(Prompt::class, $task->getPromptId());
        self::assertNotNull($prompt);
        $this->allowMcp($prompt);

        return $this->runTask($task);
    }

    private function step(Capability $capability, string $tool): TaskNode
    {
        return new TaskNode('n1', $capability, [], ['arguments' => ['text' => 'Q3']], ['server_id' => $this->serverId, 'tool' => $tool]);
    }

    /** What the worker does with the approval and resume commands waiting for it. */
    private function runWorker(): void
    {
        $bus = static::getContainer()->get(MessageBusInterface::class);
        do {
            $this->takeQueued();
            $batch = $this->queued;
            $this->queued = [];
            foreach ($batch as $envelope) {
                $message = $envelope->getMessage();
                if ($message instanceof ResumeApprovalCommand || $message instanceof ResumeSavedTaskRunCommand) {
                    $bus->dispatch($envelope->with(new ReceivedStamp(self::QUEUE)));
                }
            }
        } while ([] !== $batch);
        $this->em->clear();
    }

    /** The kernel empties the in-memory queue at the start of every request, so the commands are kept here. */
    private function takeQueued(): void
    {
        $transport = static::getContainer()->get('messenger.transport.'.self::QUEUE);
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        foreach ($transport->get() as $envelope) {
            $transport->ack($envelope);
            $this->queued[] = $envelope;
        }
    }

    private function approvalOf(SavedTaskRun $run): int
    {
        $approval = $this->em->getRepository(Approval::class)->findOneBy(['requestedBy' => sprintf('task_run:%d:n1', (int) $run->getId())]);
        self::assertInstanceOf(Approval::class, $approval, 'the waiting run asked for an approval');

        return (int) $approval->getId();
    }

    private function approvalStatus(int $approvalId): ?string
    {
        $this->em->clear();

        return $this->em->find(Approval::class, $approvalId)?->getStatus();
    }

    /**
     * @param array<string, string> $tools
     */
    private function permissions(array $tools, int $expectedStatus = 200): void
    {
        $this->authenticate();
        $this->client->request('PUT', '/api/v1/mcp-servers/'.$this->serverId.'/tool-permissions', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['tools' => $tools]));
        self::assertResponseStatusCodeSame($expectedStatus);
    }

    /**
     * @return array<string, string> tool => outcome, as the permissions page lists them
     */
    private function outcomes(): array
    {
        $this->authenticate();
        $this->client->request('GET', '/api/v1/mcp-servers/'.$this->serverId.'/tools');
        self::assertResponseIsSuccessful();
        $outcomes = array_column($this->json()['tools'], 'outcome', 'name');
        ksort($outcomes);

        return $outcomes;
    }

    private function decide(int $approvalId, string $answer): void
    {
        $this->authenticate();
        $this->client->request('POST', '/api/v1/approvals/'.$approvalId.'/'.$answer, server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseIsSuccessful();
        $this->takeQueued();
    }

    private function approvals(bool $on): void
    {
        $this->config()->setValue($this->ownerId, ToolsConfig::CONFIG_GROUP, ToolsConfig::KEY_APPROVALS_ENABLED, $on ? '1' : '0');
        // Read again by the next step, not only after the next request.
        static::getContainer()->get(LayeredConfigResolver::class)->reset();
    }

    private function authenticate(): void
    {
        $owner = $this->em->find(User::class, $this->ownerId);
        self::assertNotNull($owner);
        $this->authenticateClient($this->client, $owner);
    }

    /**
     * @return array<string, string>
     */
    private function hubNames(): array
    {
        $this->client->request('GET', '/api/v1/hub/tools', server: ['HTTP_X_API_KEY' => self::KEY]);
        self::assertResponseIsSuccessful();
        $names = [];
        foreach (array_column($this->json()['tools'], 'name') as $name) {
            foreach ([self::READ, self::WRITE, self::DELETE] as $tool) {
                if (str_ends_with((string) $name, $tool)) {
                    $names[$tool] = (string) $name;
                }
            }
        }
        self::assertCount(3, $names, 'the Hub offers every tool of the shared connection');

        return $names;
    }

    /** A topic of the owner that may use MCP connections, as the chat's plan needs it. */
    private function topicWithMcp(string $name): string
    {
        $prompt = new Prompt();
        $prompt->setOwnerId($this->ownerId);
        $prompt->setLanguage('en');
        $prompt->setTopic('mcp-'.bin2hex(random_bytes(4)));
        $prompt->setShortDescription($name);
        $prompt->setPrompt($name.'.');
        $this->em->persist($prompt);
        $this->em->flush();
        $this->allowMcp($prompt);

        return $prompt->getTopic();
    }

    private function allowMcp(Prompt $prompt): void
    {
        $meta = new PromptMeta();
        $meta->setPrompt($prompt);
        $meta->setMetaKey('tool_mcp');
        $meta->setMetaValue('1');
        $this->em->persist($meta);
        $this->em->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function config(): ConfigRepository
    {
        return static::getContainer()->get(ConfigRepository::class);
    }
}
